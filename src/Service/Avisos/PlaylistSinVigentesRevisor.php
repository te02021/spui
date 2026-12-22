<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Entity\Playlist;
use SPUI\Repository\PantallaRepository;
use SPUI\Repository\ProgramacionRepository;

/**
 * Una playlist en uso que no tiene nada para mostrar: vacía, o con todos sus
 * contenidos archivados o vencidos (diciembre 2026, etapa 6b-1). «En uso» es
 * ser el respaldo de una pantalla activa o la playlist de una regla activa
 * que no terminó. Una playlist sin usar puede estar vacía tranquila.
 */
final class PlaylistSinVigentesRevisor implements RevisorAvisos
{
    use DatosPantallaTrait;

    public const TIPO = 'playlist_sin_vigentes';

    public function __construct(
        private readonly PantallaRepository $pantallas,
        private readonly ProgramacionRepository $programaciones,
    ) {
    }

    public function tipo(): string { return self::TIPO; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        /** @var array<int, array{playlist: Playlist, usos: list<string>, edificios: array<string, ?int>}> $enUso */
        $enUso = [];
        $anotar = function (Playlist $pl, string $uso, ?int $edificio) use (&$enUso): void {
            $enUso[$pl->getId()] ??= ['playlist' => $pl, 'usos' => [], 'edificios' => []];
            $enUso[$pl->getId()]['usos'][] = $uso;
            $enUso[$pl->getId()]['edificios'][(string) $edificio] = $edificio;
        };
        foreach ($this->pantallas->findAll() as $p) {
            if ($p->isActiva() && $p->getPlaylistFallback() !== null) {
                $anotar($p->getPlaylistFallback(), 'el respaldo de «' . $p->getNombre() . '»', self::edificioDePantalla($p));
            }
        }
        foreach ($this->programaciones->findAll() as $r) {
            if ($r->getPlaylist() !== null && self::reglaEnJuego($r, $ahora)) {
                $anotar($r->getPlaylist(), 'una regla para ' . self::alcanceDe($r), self::edificioDeRegla($r));
            }
        }

        foreach ($enUso as ['playlist' => $pl, 'usos' => $usos, 'edificios' => $edificios]) {
            if ($pl->getItemsVigentes($ahora) !== []) {
                continue;
            }
            $n = $pl->getItems()->count();
            // De un solo edificio, se filtra por él; si se usa en varios (o en
            // una regla para todas), lo ve todo el mundo.
            $edificio = count($edificios) === 1 ? array_values($edificios)[0] : null;
            yield new AvisoDetectado(
                clave: self::TIPO . ':' . $pl->getId(),
                categoria: 'sin_contenido',
                nivel: 'atencion',
                titulo: 'La playlist «' . $pl->getNombre() . '» no tiene contenidos para mostrar',
                detalle: ($n === 0 ? 'No tiene contenidos.' : ($n === 1 ? 'Su contenido está archivado o vencido.' : 'Sus ' . $n . ' contenidos están archivados o vencidos.')) . "\n"
                    . 'La usa' . (count($usos) > 1 ? 'n' : '') . ': ' . implode(', ', array_unique($usos)) . ".\n"
                    . 'Sumale contenidos vigentes, o cambiá la playlist donde se usa.',
                ruta: 'spui_cms_playlists_index',
                rutaParametros: ['q' => $pl->getNombre()],
                entidadTipo: 'playlist',
                entidadId: $pl->getId(),
                edificioId: $edificio,
            );
        }
    }
}
