<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Repository\EventoReproductorRepository;

/**
 * Un reproductor que se reinició solo más de 2 veces en 24 horas (diciembre
 * 2026, etapa 6b-1): sale del Historial, de los arranques que la Pi anota
 * como un fallo del programa o un apagado sin cerrar (pi-client/spui/
 * eventos.py, _CAUSAS: «fallo» y «corte»). Los reinicios pedidos desde el
 * panel, las actualizaciones y los reinicios ordenados no cuentan. Se cierra
 * cuando en las últimas 24 h quedan 2 o menos.
 */
final class ReiniciosInesperadosRevisor implements RevisorAvisos
{
    use DatosReproductorTrait;

    public const TIPO = 'reinicios_inesperados';
    public const MAXIMO = 2;
    private const CAUSAS = [
        'fallo' => 'el programa se cerró por un fallo',
        'corte' => 'se apagó sin cerrar: un corte de corriente o un reinicio forzado',
    ];

    public function __construct(private readonly EventoReproductorRepository $eventos)
    {
    }

    public function tipo(): string { return self::TIPO; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        $porReproductor = [];
        foreach ($this->eventos->arranquesDesde($ahora->modify('-24 hours')) as $e) {
            $datos = $e->getDatos() ?? [];
            if (!isset(self::CAUSAS[$datos['causa'] ?? '']) || isset($datos['comando_id'])) {
                continue;
            }
            $porReproductor[(int) $e->getReproductor()->getId()][] = $e;
        }
        foreach ($porReproductor as $id => $arranques) {
            if (count($arranques) <= self::MAXIMO) {
                continue;
            }
            $r = $arranques[0]->getReproductor();
            $lineas = [];
            foreach ($arranques as $e) {
                $lineas[] = $e->getOcurridoEn()->format('d/m H:i') . ($e->isHoraAproximada() ? ' (aprox.)' : '') . ': ' . self::CAUSAS[$e->getDatos()['causa']];
            }
            $cortes = count(array_filter($arranques, static fn($e) => $e->getDatos()['causa'] === 'corte'));
            yield new AvisoDetectado(
                clave: self::TIPO . ':' . $id,
                categoria: 'problemas_pi',
                nivel: 'atencion',
                titulo: '«' . $r->getHostname() . '» se reinició solo ' . count($arranques) . ' veces en 24 horas',
                detalle: implode("\n", $lineas) . "\n"
                    . ($cortes === count($arranques)
                        ? 'Todos fueron apagados sin cerrar: revisá su alimentación (la fuente y el enchufe).'
                        : 'Mirá su Historial: si son fallos del programa, ahí está lo que pasó antes de cada uno.'),
                ruta: 'spui_cms_reproductores_historial',
                rutaParametros: ['id' => $id],
                entidadTipo: 'reproductor',
                entidadId: $id,
                edificioId: self::edificioDe($r),
            );
        }
    }
}
