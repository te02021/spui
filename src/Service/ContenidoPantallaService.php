<?php

declare(strict_types=1);

namespace SPUI\Service;

use DateTimeImmutable;
use SPUI\Entity\Pantalla;
use SPUI\Entity\Playlist;
use SPUI\Entity\Programacion;
use SPUI\Repository\ProgramacionRepository;

/**
 * Qué muestra una pantalla en un momento dado (diciembre 2026, sacado de
 * SyncController para que el aviso «pantalla sin contenido» use el mismo
 * criterio que la Pi y no puedan discrepar):
 *
 *   1. gana la primera regla vigente que está en horario (ya vienen ordenadas
 *      por prioridad, especificidad e id: ProgramacionRepository);
 *   2. si no hay, o su playlist no tiene nada vigente (todo archivado o
 *      vencido), la playlist de respaldo de la pantalla, como si no hubiera
 *      regla;
 *   3. si eso tampoco tiene nada, la Pi muestra la pantalla de espera.
 */
final class ContenidoPantallaService
{
    public function __construct(
        private readonly ProgramacionRepository $programaciones,
        private readonly HorarioProgramacionService $horario,
    ) {
    }

    /**
     * @return array{vigentes: Programacion[], regla: ?Programacion, playlist: ?Playlist}
     *         vigentes: las de findVigentesParaPantalla() (el sync las usa para el próximo cambio)
     */
    public function resolver(Pantalla $pantalla, DateTimeImmutable $ahora): array
    {
        $vigentes = $this->programaciones->findVigentesParaPantalla($pantalla);
        $regla = null;
        foreach ($vigentes as $prog) {
            if ($this->horario->dentroDelHorario($prog, $ahora)) {
                $regla = $prog;
                break;
            }
        }
        $playlist = $regla?->getPlaylist();
        if (($playlist === null || $playlist->getItemsVigentes($ahora) === []) && $pantalla->getPlaylistFallback() !== null) {
            $playlist = $pantalla->getPlaylistFallback();
        }
        return ['vigentes' => $vigentes, 'regla' => $regla, 'playlist' => $playlist];
    }

    /** Si la Pi mostraría la pantalla de espera: no hay nada vigente para mostrar. */
    public function sinNadaQueMostrar(Pantalla $pantalla, DateTimeImmutable $ahora): bool
    {
        $playlist = $this->resolver($pantalla, $ahora)['playlist'];
        return $playlist === null || $playlist->getItemsVigentes($ahora) === [];
    }
}
