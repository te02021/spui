<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Repository\AvisoRepository;
use SPUI\Repository\ReproductorRepository;
use SPUI\Repository\TelemetriaRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Temperatura alta: se abre en el umbral (80 °C) y se cierra recién bajo
 * 75 °C, para que no abra y cierre con cada lectura alrededor de 80. Sólo
 * con una lectura de los últimos 15 minutos: una Pi que dejó de reportar
 * caliente ya tiene su aviso de desconectada.
 */
final class TemperaturaAltaRevisor implements RevisorAvisos
{
    use DatosReproductorTrait;

    public const CIERRA_BAJO = 75.0;
    public const LECTURA_RECIENTE_SEG = 900;

    public function __construct(
        private readonly ReproductorRepository $reproductores,
        private readonly TelemetriaRepository $telemetria,
        private readonly AvisoRepository $avisos,
        #[Autowire('%env(float:default:spui_temp_alerta_default:SPUI_TEMP_ALERTA_CELSIUS)%')]
        private readonly float $umbral,
    ) {
    }

    public function tipo(): string { return 'temperatura_alta'; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        $reproductores = $this->reproductores->findAll();
        $ultimas = $this->telemetria->findUltimaPorReproductor($reproductores);
        $abiertos = $this->avisos->abiertosPorClave([$this->tipo()]);
        foreach ($reproductores as $r) {
            $t = $ultimas[$r->getId()] ?? null;
            if ($t === null || $ahora->getTimestamp() - $t->getRegistradoEn()->getTimestamp() > self::LECTURA_RECIENTE_SEG) {
                continue;
            }
            $clave = $this->tipo() . ':' . $r->getId();
            $temp = $t->getTemperaturaSocCelsius();
            if ($temp < $this->umbral && !($temp >= self::CIERRA_BAJO && isset($abiertos[$clave]))) {
                continue;
            }
            [$ruta, $param] = self::enlaceA($r);
            yield new AvisoDetectado(
                clave: $clave,
                categoria: 'rendimiento',
                nivel: 'urgente',
                titulo: '«' . $r->getHostname() . '» con temperatura alta',
                detalle: 'Llegó a ' . number_format($temp, 1, ',', '') . ' °C, por encima de '
                    . number_format($this->umbral, 0, ',', '') . ' °C: la Raspberry Pi se frena. El aviso se cierra cuando baja de '
                    . number_format(self::CIERRA_BAJO, 0, ',', '') . " °C.\n"
                    . 'Revisá la ventilación y el disipador.',
                ruta: 'spui_cms_reproductores_telemetria',
                rutaParametros: ['id' => $r->getId()],
                entidadTipo: 'reproductor',
                entidadId: $r->getId(),
                edificioId: self::edificioDe($r),
            );
        }
    }
}
