<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Repository\PantallaRepository;

/**
 * Una pantalla activa sin playlist de respaldo (diciembre 2026, etapa 6b-1;
 * de nivel «atención», decisión de Mateo del 15/12/2026): cuando ninguna
 * regla esté en horario, va a mostrar la pantalla de espera.
 */
final class PantallaSinRespaldoRevisor implements RevisorAvisos
{
    use DatosPantallaTrait;

    public const TIPO = 'pantalla_sin_respaldo';

    public function __construct(private readonly PantallaRepository $pantallas)
    {
    }

    public function tipo(): string { return self::TIPO; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        foreach ($this->pantallas->findAll() as $p) {
            if (!$p->isActiva() || $p->getPlaylistFallback() !== null) {
                continue;
            }
            [$ruta, $param] = self::enlaceAPantalla($p);
            yield new AvisoDetectado(
                clave: self::TIPO . ':' . $p->getId(),
                categoria: 'sin_contenido',
                nivel: 'atencion',
                titulo: '«' . $p->getNombre() . '» no tiene playlist de respaldo',
                detalle: self::lugarDe($p) . "\n"
                    . 'Cuando no haya ninguna regla de Programación en horario, va a mostrar la pantalla de espera. Asignale una playlist de respaldo.',
                ruta: $ruta,
                rutaParametros: $param,
                entidadTipo: 'pantalla',
                entidadId: $p->getId(),
                edificioId: self::edificioDePantalla($p),
            );
        }
    }
}
