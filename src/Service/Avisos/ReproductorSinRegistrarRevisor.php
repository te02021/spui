<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Repository\ReproductorRepository;

/**
 * Dado de alta hace más de una hora y nunca dio señal. Recién dado de alta,
 * todavía no se instaló: no es un problema (decisión de Mateo, 21/12/2026).
 */
final class ReproductorSinRegistrarRevisor implements RevisorAvisos
{
    use DatosReproductorTrait;

    public const ESPERA_SEG = 3600;

    public function __construct(private readonly ReproductorRepository $reproductores)
    {
    }

    public function tipo(): string { return 'reproductor_sin_registrar'; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        foreach ($this->reproductores->findAll() as $r) {
            if ($r->getUltimoHeartbeat() !== null) {
                continue;
            }
            $alta = $r->getCreadoEn();
            if ($alta !== null && $ahora->getTimestamp() - $alta->getTimestamp() < self::ESPERA_SEG) {
                continue;
            }
            [$ruta, $param] = self::enlaceA($r);
            yield new AvisoDetectado(
                clave: $this->tipo() . ':' . $r->getId(),
                categoria: 'conexion',
                nivel: 'atencion',
                titulo: '«' . $r->getHostname() . '» nunca dio señal',
                detalle: self::pantallasDe($r) . "\n"
                    . 'Revisá que la Raspberry Pi esté encendida y con red, y que tenga cargadas su clave y la dirección del servidor.',
                ruta: $ruta,
                rutaParametros: $param,
                entidadTipo: 'reproductor',
                entidadId: $r->getId(),
                edificioId: self::edificioDe($r),
            );
        }
    }
}
