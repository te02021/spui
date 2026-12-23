<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Service\PlaylistsEnUsoService;

/**
 * Una playlist en uso que no tiene nada para mostrar: vacía, o con todos sus
 * contenidos archivados o vencidos (diciembre 2026, etapa 6b-1). «En uso» es
 * ser el respaldo de una pantalla activa o la playlist de una regla activa
 * que no terminó. Una playlist sin usar puede estar vacía tranquila.
 */
final class PlaylistSinVigentesRevisor implements RevisorAvisos
{
    public const TIPO = 'playlist_sin_vigentes';

    public function __construct(private readonly PlaylistsEnUsoService $enUso)
    {
    }

    public function tipo(): string { return self::TIPO; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        foreach ($this->enUso->enUso($ahora) as ['playlist' => $pl, 'usos' => $usos, 'edificios' => $edificios]) {
            if ($pl->getItemsVigentes($ahora) !== []) {
                continue;
            }
            $n = $pl->getItems()->count();
            $edificio = PlaylistsEnUsoService::edificioUnico($edificios);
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
