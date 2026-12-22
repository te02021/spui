<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Repository\ReproductorRepository;

/** Lo que la Pi informa en su heartbeat: puede estar conectada y no mostrar nada. */
final class ProblemaInformadoRevisor implements RevisorAvisos
{
    use DatosReproductorTrait;

    public function __construct(private readonly ReproductorRepository $reproductores)
    {
    }

    public function tipo(): string { return 'problema_informado'; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        foreach ($this->reproductores->findAll() as $r) {
            if (!$r->tieneProblemas()) {
                continue;
            }
            $n = count($r->getDiagnostico());
            [$ruta, $param] = self::enlaceA($r);
            yield new AvisoDetectado(
                clave: $this->tipo() . ':' . $r->getId(),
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
