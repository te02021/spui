<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Repository\PantallaRepository;
use SPUI\Service\ContenidoPantallaService;
use SPUI\Service\EnergiaPantallaService;

/**
 * Una pantalla que en su horario de encendido no tiene nada para mostrar: la
 * Pi muestra la pantalla de espera (diciembre 2026, etapa 6b-1). Se decide
 * con ContenidoPantallaService, el mismo criterio del sync, así que el aviso
 * y lo que se ve en el TV no pueden discrepar. Sólo pantallas activas con un
 * reproductor: sin reproductor no se muestra nada en ningún lado.
 */
final class PantallaSinContenidoRevisor implements RevisorAvisos
{
    use DatosPantallaTrait;

    public const TIPO = 'pantalla_sin_contenido';

    public function __construct(
        private readonly PantallaRepository $pantallas,
        private readonly ContenidoPantallaService $contenido,
        private readonly EnergiaPantallaService $energia,
    ) {
    }

    public function tipo(): string { return self::TIPO; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        foreach ($this->pantallas->findAll() as $p) {
            if (!$p->isActiva() || $p->getReproductor() === null || !$this->energia->encendida($p, $ahora)) {
                continue;
            }
            ['regla' => $regla, 'playlist' => $playlist] = $this->contenido->resolver($p, $ahora);
            if ($playlist !== null && $playlist->getItemsVigentes($ahora) !== []) {
                continue;
            }
            $respaldo = $p->getPlaylistFallback();
            $porQue = ($regla !== null
                    ? 'La regla en horario usa «' . $regla->getPlaylist()?->getNombre() . '», que no tiene contenidos vigentes'
                    : 'No hay ninguna regla de Programación en horario')
                . ($respaldo === null
                    ? ', y no tiene playlist de respaldo.'
                    : ', y su playlist de respaldo, «' . $respaldo->getNombre() . '», tampoco tiene contenidos vigentes.');
            [$ruta, $param] = self::enlaceAPantalla($p);
            yield new AvisoDetectado(
                clave: self::TIPO . ':' . $p->getId(),
                categoria: 'sin_contenido',
                nivel: 'urgente',
                titulo: '«' . $p->getNombre() . '» no tiene nada para mostrar',
                detalle: self::lugarDe($p) . ' · ' . $p->getReproductor()->getHostname() . "\n"
                    . $porQue . "\n"
                    . 'Mientras tanto muestra la pantalla de espera: asignale una playlist de respaldo con contenidos.',
                ruta: $ruta,
                rutaParametros: $param,
                entidadTipo: 'pantalla',
                entidadId: $p->getId(),
                edificioId: self::edificioDePantalla($p),
            );
        }
    }
}
