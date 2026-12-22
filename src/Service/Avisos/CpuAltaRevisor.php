<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Repository\ReproductorRepository;
use SPUI\Repository\TelemetriaRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** CPU alta sostenida: el promedio de los últimos 10 minutos, como el Dashboard de antes. */
final class CpuAltaRevisor implements RevisorAvisos
{
    use DatosReproductorTrait;

    public function __construct(
        private readonly ReproductorRepository $reproductores,
        private readonly TelemetriaRepository $telemetria,
        #[Autowire('%env(float:default:spui_cpu_alerta_default:SPUI_CPU_ALERTA_PORCENTAJE)%')]
        private readonly float $umbral,
    ) {
    }

    public function tipo(): string { return 'cpu_alta'; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        $reproductores = $this->reproductores->findAll();
        $altos = $this->telemetria->findCpuAlta($reproductores, $ahora->modify('-10 minutes'), $this->umbral);
        foreach ($reproductores as $r) {
            if (!isset($altos[$r->getId()])) {
                continue;
            }
            yield new AvisoDetectado(
                clave: $this->tipo() . ':' . $r->getId(),
                categoria: 'rendimiento',
                nivel: 'atencion',
                titulo: '«' . $r->getHostname() . '» con la CPU al ' . number_format($altos[$r->getId()], 0) . ' %',
                detalle: 'Promedio de los últimos 10 minutos, por encima del ' . number_format($this->umbral, 0) . " %: el reproductor puede trabarse.\n"
                    . 'Revisá qué está mostrando (un video muy pesado) en su telemetría.',
                ruta: 'spui_cms_reproductores_telemetria',
                rutaParametros: ['id' => $r->getId()],
                entidadTipo: 'reproductor',
                entidadId: $r->getId(),
                edificioId: self::edificioDe($r),
            );
        }
    }
}
