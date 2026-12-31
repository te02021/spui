<?php

declare(strict_types=1);

namespace SPUI\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use SPUI\Repository\AvisoSilencioRepository;

/**
 * Quién silenció un aviso, o le quitó el silencio, cuándo y por qué
 * (diciembre 2026, etapa 6a de las notificaciones). Silenciar es para todos y
 * con un motivo obligatorio, y queda en la historia (decisión de Mateo,
 * 15/12/2026): el aviso guarda sólo el silencio vigente, esto guarda todos.
 */
#[ORM\Entity(repositoryClass: AvisoSilencioRepository::class)]
#[ORM\Table(name: 'aviso_silencio')]
#[ORM\Index(name: 'idx_aviso_silencio_aviso', columns: ['aviso_id', 'en'])]
class AvisoSilencio
{
    public const SILENCIAR = 'silenciar';
    public const QUITAR    = 'quitar';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer', options: ['unsigned' => true])]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Aviso::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Aviso $aviso;

    /** silenciar | quitar */
    #[ORM\Column(length: 10)]
    private string $accion;

    /** Obligatorio al silenciar; al quitar el silencio, no se pide. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $motivo;

    #[ORM\Column]
    private int $porId;

    /** El usuario de la intranet (su email), como «pedido por» de un reinicio. */
    #[ORM\Column(length: 180)]
    private string $por;

    #[ORM\Column]
    private DateTimeImmutable $en;

    public function __construct(Aviso $aviso, string $accion, ?string $motivo, int $porId, string $por, DateTimeImmutable $en)
    {
        $this->aviso = $aviso;
        $this->accion = $accion;
        $this->motivo = $motivo;
        $this->porId = $porId;
        $this->por = $por;
        $this->en = $en;
    }

    public function getId(): ?int { return $this->id; }
    public function getAviso(): Aviso { return $this->aviso; }
    public function getAccion(): string { return $this->accion; }
    public function esSilenciar(): bool { return $this->accion === self::SILENCIAR; }
    public function getMotivo(): ?string { return $this->motivo; }
    public function getPorId(): int { return $this->porId; }
    public function getPor(): string { return $this->por; }
    public function getEn(): DateTimeImmutable { return $this->en; }
}
