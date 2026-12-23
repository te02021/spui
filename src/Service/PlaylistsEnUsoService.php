<?php

declare(strict_types=1);

namespace SPUI\Service;

use DateTimeImmutable;
use SPUI\Entity\Playlist;
use SPUI\Entity\Programacion;
use SPUI\Repository\PantallaRepository;
use SPUI\Repository\ProgramacionRepository;

/**
 * Qué playlists están en uso y dónde (diciembre 2026, etapas 6b-1 y 6b-2): el
 * respaldo de una pantalla activa, o la playlist de una regla activa que no
 * terminó. Lo usan el aviso «playlist sin contenidos» y los de vencimiento de
 * QR y contenidos (decisión de Mateo, 23/12/2026: sólo avisa lo que está en
 * uso), para que los dos digan lo mismo de qué se está usando.
 */
final class PlaylistsEnUsoService
{
    public function __construct(
        private readonly PantallaRepository $pantallas,
        private readonly ProgramacionRepository $programaciones,
    ) {
    }

    /**
     * @return array<int, array{playlist: Playlist, usos: list<string>, edificios: array<string, ?int>}>
     *         por id de playlist: dónde se usa, en palabras, y de qué edificios
     *         (null: una regla para todas las pantallas)
     */
    public function enUso(DateTimeImmutable $ahora): array
    {
        $enUso = [];
        $anotar = function (Playlist $pl, string $uso, ?int $edificio) use (&$enUso): void {
            $enUso[$pl->getId()] ??= ['playlist' => $pl, 'usos' => [], 'edificios' => []];
            if (!in_array($uso, $enUso[$pl->getId()]['usos'], true)) {
                $enUso[$pl->getId()]['usos'][] = $uso;
            }
            $enUso[$pl->getId()]['edificios'][(string) $edificio] = $edificio;
        };
        foreach ($this->pantallas->findAll() as $p) {
            if ($p->isActiva() && $p->getPlaylistFallback() !== null) {
                $anotar($p->getPlaylistFallback(), 'el respaldo de «' . $p->getNombre() . '»', $p->getUbicacion()->getEdificio()->getId());
            }
        }
        foreach ($this->programaciones->findAll() as $r) {
            if ($r->getPlaylist() !== null && self::reglaEnJuego($r, $ahora)) {
                $anotar($r->getPlaylist(), 'una regla para ' . self::alcanceDe($r), self::edificioDeRegla($r));
            }
        }
        return $enUso;
    }

    /** De un solo edificio, ese; si se usa en varios (o en una regla para todas), null: lo ve todo el mundo. */
    public static function edificioUnico(array $edificios): ?int
    {
        return count($edificios) === 1 ? array_values($edificios)[0] : null;
    }

    /** Si una regla sigue en juego: activa y sin terminar (su fecha de fin no pasó). */
    public static function reglaEnJuego(Programacion $r, DateTimeImmutable $ahora): bool
    {
        return $r->isActivo() && ($r->getFechaFin() === null || $r->getFechaFin()->format('Y-m-d') >= $ahora->format('Y-m-d'));
    }

    /** A qué apunta una regla, en palabras: «la pantalla «Aula 3»», «todas las pantallas»… */
    public static function alcanceDe(Programacion $r): string
    {
        if ($r->getPantalla() !== null) {
            return 'la pantalla «' . $r->getPantalla()->getNombre() . '»';
        }
        if ($r->getUbicacion() !== null) {
            $u = $r->getUbicacion();
            return 'la ubicación «' . implode(' · ', array_filter([$u->getEdificio()->getNombre(), $u->getSector()])) . '»';
        }
        if ($r->getEdificio() !== null) {
            return 'el edificio «' . $r->getEdificio()->getNombre() . '»';
        }
        return 'todas las pantallas';
    }

    /** El edificio al que apunta una regla, o null si es de todas. */
    public static function edificioDeRegla(Programacion $r): ?int
    {
        return $r->getPantalla()?->getUbicacion()->getEdificio()->getId()
            ?? $r->getUbicacion()?->getEdificio()->getId()
            ?? $r->getEdificio()?->getId();
    }
}
