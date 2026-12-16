<?php

declare(strict_types=1);

namespace SPUI\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use SPUI\Repository\PlaylistItemRepository;

#[ORM\Entity(repositoryClass: PlaylistItemRepository::class)]
#[ORM\Table(name: 'playlist_item')]
#[ORM\UniqueConstraint(name: 'uq_playlist_orden', columns: ['playlist_id', 'orden'])]
class PlaylistItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer', options: ['unsigned' => true])]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Playlist::class, inversedBy: 'items')]
    #[ORM\JoinColumn(nullable: false)]
    private Playlist $playlist;

    #[ORM\ManyToOne(targetEntity: Contenido::class, inversedBy: 'playlistItems')]
    #[ORM\JoinColumn(nullable: false)]
    private Contenido $contenido;

    #[ORM\Column(type: 'smallint', options: ['unsigned' => true])]
    private int $orden;

    public function getId(): ?int { return $this->id; }

    public function getPlaylist(): Playlist { return $this->playlist; }
    public function setPlaylist(Playlist $playlist): static { $this->playlist = $playlist; return $this; }

    public function getContenido(): Contenido { return $this->contenido; }
    public function setContenido(Contenido $contenido): static { $this->contenido = $contenido; return $this; }

    public function getOrden(): int { return $this->orden; }
    public function setOrden(int $orden): static { $this->orden = $orden; return $this; }

    /**
     * Segundos que dura un contenido permanente cuando comparte la playlist con
     * otros: "permanente" dentro de una rotación dejaría a los demás sin verse.
     */
    public const DURACION_EN_ROTACION = 10;

    /**
     * Cuánto dura este ítem en pantalla, en segundos, o null si queda fijo.
     *
     * La duración la define el contenido y sólo el contenido: antes existía un
     * duracion_override_seg por ítem que permitía pisarla en cada playlist, y
     * eso dejaba dos fuentes de verdad para el mismo dato. Lo que sí depende de
     * la playlist es qué pasa con un contenido sin duración, y esa regla vive
     * acá y en ningún otro lado: es lo que recibe la Pi (SyncController) y lo
     * que muestra la ventana de ítems (etiquetaDuracion(); playlists/items.js
     * repite la misma regla para recalcular mientras se arma la lista).
     *
     *   - Video: dura lo que dura el archivo (se lee al subirlo). Si es el
     *     único contenido de la playlist, null: se repite en bucle.
     *   - Con duración propia: esa duración.
     *   - Permanente y único contenido: null, queda fijo en pantalla.
     *   - Permanente en una playlist con otros: DURACION_EN_ROTACION.
     *
     * Un cronograma no tiene duración propia y cae en las dos últimas, pero
     * en la Pi el número no es lo que dura: con un valor (en rotación) pasa
     * todas sus páginas una vez y sigue; con null (único) gira sin fin
     * (pi-client/spui/player.py, _mostrar_cronograma). Por eso el valor no se
     * toca y sólo cambia el texto (etiquetaDuracion, 16/12/2026): si pasara a
     * null en rotación, el cronograma no se iría nunca de la pantalla.
     */
    public function getDuracionEfectiva(?DateTimeImmutable $ahora = null): ?int
    {
        $propia = $this->contenido->getDuracionSegundos();
        if (!$this->contenido->seMuestraEl($ahora)) {
            return null;
        }
        // Cuentan sólo los que se ven: un archivado o un vencido no está en pantalla.
        $unico  = count($this->playlist->getItemsVigentes($ahora)) <= 1;

        if ($this->contenido->esVideo()) {
            return $unico ? null : $propia;
        }
        if ($propia !== null) {
            return $propia;
        }

        return $unico ? null : self::DURACION_EN_ROTACION;
    }

    /** Lo que muestra la ventana de ítems: exactamente lo que va a pasar en pantalla. */
    public function etiquetaDuracion(?DateTimeImmutable $ahora = null): string
    {
        $motivo = $this->contenido->motivoNoSeMuestra($ahora);
        if ($motivo !== null) {
            return $motivo === Contenido::NO_SE_MUESTRA_POR_EMPEZAR ? 'Todavía no se muestra' : 'No se muestra';
        }
        $unico = count($this->playlist->getItemsVigentes($ahora)) <= 1;

        // Un cronograma pasa todas sus páginas, cada una con sus segundos, y
        // recién después sigue: el número de getDuracionEfectiva() no es lo
        // que dura (16/12/2026: decía "10 s" en una playlist compartida).
        if ($this->contenido->esCronograma()) {
            return $unico ? 'En bucle' : 'Según sus páginas';
        }

        $segundos = $this->getDuracionEfectiva($ahora);
        if ($segundos !== null) {
            return Contenido::duracionLegible($segundos);
        }

        if ($this->contenido->esVideo()) {
            // Único video de la playlist, o uno cargado antes de que se leyera
            // la duración del archivo: en los dos casos se ve completo.
            return $unico ? 'En bucle' : 'Hasta que termine';
        }

        return 'Permanente';
    }
}
