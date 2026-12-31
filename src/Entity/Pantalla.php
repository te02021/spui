<?php

declare(strict_types=1);

namespace SPUI\Entity;

use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use SPUI\Enum\EstadoPantalla;
use SPUI\Repository\PantallaRepository;

#[ORM\Entity(repositoryClass: PantallaRepository::class)]
#[ORM\Table(name: 'pantalla')]
#[ORM\HasLifecycleCallbacks]
class Pantalla
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer', options: ['unsigned' => true])]
    private ?int $id = null;

    #[ORM\Column(length: 150)]
    private string $nombre;

    #[ORM\ManyToOne(targetEntity: Ubicacion::class, inversedBy: 'pantallas')]
    #[ORM\JoinColumn(nullable: false)]
    private Ubicacion $ubicacion;

    /** Reproductor (Raspberry Pi) que controla esta pantalla — nullable hasta ser asignado */
    #[ORM\ManyToOne(targetEntity: Reproductor::class, inversedBy: 'pantallas')]
    #[ORM\JoinColumn(nullable: true)]
    private ?Reproductor $reproductor = null;

    /** Playlist que se reproduce cuando ninguna programación aplica en el momento actual */
    #[ORM\ManyToOne(targetEntity: Playlist::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?Playlist $playlistFallback = null;

    // IP, MAC y resolución se sacaron el 30/10/2026: se cargaban a mano, nada
    // los usaba (la Pi reproduce a pantalla completa en lo que detecta por
    // HDMI e informa su propia red) y se desactualizaban solos.

    #[ORM\Column(enumType: EstadoPantalla::class)]
    private EstadoPantalla $estado = EstadoPantalla::Activo;

    /**
     * Volumen del sonido que manda la Pi, de 0 a 100 %, relativo al volumen
     * del TV (como el brillo): el TV queda en el nivel que le dejó quien lo
     * instaló y desde acá se baja por debajo de ese nivel. 0 es silencio.
     * Contenido: los videos. Alertas: el sonido y el video de una alerta.
     * (Diciembre 2026, plan §3B.C.)
     */
    #[ORM\Column(type: 'smallint', options: ['unsigned' => true, 'default' => 100])]
    private int $volumenContenido = 100;

    #[ORM\Column(type: 'smallint', options: ['unsigned' => true, 'default' => 100])]
    private int $volumenAlertas = 100;

    #[ORM\Column]
    private DateTimeImmutable $creadoEn;

    #[ORM\Column]
    private DateTimeImmutable $actualizadoEn;

    #[ORM\OneToMany(mappedBy: 'pantalla', targetEntity: Programacion::class)]
    private Collection $programaciones;

    #[ORM\OneToMany(mappedBy: 'pantalla', targetEntity: ProgramacionEnergetica::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $programacionesEnergeticas;

    /**
     * Alertas dirigidas explícitamente a esta pantalla.
     * Las alertas globales (sin pantallas elegidas) no aparecen acá pero
     * igual se muestran en todas.
     *
     * @var Collection<int, AlertaEmergencia>
     */
    #[ORM\ManyToMany(targetEntity: AlertaEmergencia::class, mappedBy: 'pantallas')]
    private Collection $alertas;

    public function __construct()
    {
        $this->creadoEn                  = new DateTimeImmutable();
        $this->actualizadoEn             = new DateTimeImmutable();
        $this->programaciones            = new ArrayCollection();
        $this->programacionesEnergeticas = new ArrayCollection();
        $this->alertas                   = new ArrayCollection();
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->actualizadoEn = new DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }

    public function getNombre(): string { return $this->nombre; }
    public function setNombre(string $nombre): static { $this->nombre = $nombre; return $this; }

    public function getUbicacion(): Ubicacion { return $this->ubicacion; }
    public function setUbicacion(Ubicacion $ubicacion): static { $this->ubicacion = $ubicacion; return $this; }

    public function getReproductor(): ?Reproductor { return $this->reproductor; }
    public function setReproductor(?Reproductor $reproductor): static { $this->reproductor = $reproductor; return $this; }

    public function getPlaylistFallback(): ?Playlist { return $this->playlistFallback; }
    public function setPlaylistFallback(?Playlist $playlist): static { $this->playlistFallback = $playlist; return $this; }

    public function getEstado(): EstadoPantalla { return $this->estado; }

    /** El switch Activa/Inactiva del formulario (PantallaType) lee y escribe por acá. */
    public function isActiva(): bool { return $this->estado === EstadoPantalla::Activo; }
    public function setActiva(?bool $activa): static
    {
        $this->estado = $activa ? EstadoPantalla::Activo : EstadoPantalla::Inactivo;
        return $this;
    }
    public function setEstado(?EstadoPantalla $estado): static { if ($estado !== null) { $this->estado = $estado; } return $this; }

    // Los setters aceptan null: el form mapea antes de validar, y un campo
    // vacío lo frena el NotBlank de PantallaType, no un TypeError.
    public function getVolumenContenido(): int { return $this->volumenContenido; }
    public function setVolumenContenido(?int $volumen): static { if ($volumen !== null) { $this->volumenContenido = max(0, min(100, $volumen)); } return $this; }

    public function getVolumenAlertas(): int { return $this->volumenAlertas; }
    public function setVolumenAlertas(?int $volumen): static { if ($volumen !== null) { $this->volumenAlertas = max(0, min(100, $volumen)); } return $this; }

    public function getCreadoEn(): DateTimeImmutable { return $this->creadoEn; }
    public function getActualizadoEn(): DateTimeImmutable { return $this->actualizadoEn; }

    public function getProgramaciones(): Collection { return $this->programaciones; }
    public function getProgramacionesEnergeticas(): Collection { return $this->programacionesEnergeticas; }

    /** @return Collection<int, AlertaEmergencia> */
    public function getAlertas(): Collection { return $this->alertas; }
}
