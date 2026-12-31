<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Repository\AvisoRepository;
use SPUI\Repository\EventoReproductorRepository;
use SPUI\Repository\ReproductorRepository;

/**
 * Lo que la Pi informa en su heartbeat: puede estar conectada y no mostrar nada.
 *
 * Recién arrancada, la Pi manda su diagnóstico vacío: detectar la pantalla le
 * lleva alrededor de un minuto. Sin margen, el aviso se cerraba en cada
 * reinicio y se volvía a abrir al minuto como nuevo y sin leer (22/12/2026,
 * en la VM). En los primeros 3 minutos después de un arranque (el evento del
 * Historial), lo abierto sigue abierto; lo mismo hace la Pi con su Historial.
 */
final class ProblemaInformadoRevisor implements RevisorAvisos
{
    use DatosReproductorTrait;

    public const GRACIA_AL_ARRANCAR_SEG = 180;

    public function __construct(
        private readonly ReproductorRepository $reproductores,
        private readonly AvisoRepository $avisos,
        private readonly EventoReproductorRepository $eventos,
    ) {
    }

    public function tipo(): string { return 'problema_informado'; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        $abiertos = $this->avisos->abiertosPorClave([$this->tipo()]);
        $arranques = $this->eventos->ultimoArranquePorReproductor();
        foreach ($this->reproductores->findAll() as $r) {
            $clave = $this->tipo() . ':' . $r->getId();
            if (!$r->tieneProblemas()) {
                $arranco = $arranques[$r->getId()] ?? null;
                if (isset($abiertos[$clave]) && $arranco !== null
                    && $ahora->getTimestamp() - $arranco->getTimestamp() < self::GRACIA_AL_ARRANCAR_SEG) {
                    // Sigue como estaba: todavía no se sabe si se resolvió.
                    $a = $abiertos[$clave];
                    yield new AvisoDetectado($clave, $a->getCategoria(), $a->getNivel(), $a->getTitulo(), $a->getDetalle(),
                        $a->getRuta(), $a->getRutaParametros(), 'reproductor', $r->getId(), $a->getEdificioId());
                }
                continue;
            }
            $n = count($r->getDiagnostico());
            [$ruta, $param] = self::enlaceA($r);
            yield new AvisoDetectado(
                clave: $clave,
                categoria: 'problemas_pi',
                nivel: 'atencion',
                titulo: '«' . $r->getHostname() . '» informa ' . ($n === 1 ? 'un problema' : $n . ' problemas'),
                detalle: implode("\n", $r->getDiagnostico()),
                ruta: $ruta,
                rutaParametros: $param,
                entidadTipo: 'reproductor',
                entidadId: $r->getId(),
                edificioId: self::edificioDe($r),
            );
        }
    }
}
