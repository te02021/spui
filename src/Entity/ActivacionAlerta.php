<?php

declare(strict_types=1);

namespace SPUI\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use SPUI\Repository\ActivacionAlertaRepository;

/**
 * Una vez que se activó una alerta (diciembre 2026, etapa 9): cuándo, quién,
 * cuándo terminó y cómo (la desactivaron o venció). AlertaEmergencia guarda
 * sólo la última activación; esto es la historia, para el reporte semanal.
 */
#[ORM\Entity(repositoryClass: ActivacionAlertaRepository::class)]
#[ORM\Table(name: 'activacion_alerta')]
#[ORM\Index(name: 'idx_activacion_alerta_en', columns: ['activada_en'])]
class ActivacionAlerta
{
    public const DESACTIVADA = 'desactivada';
    public const VENCIO      = 'vencio';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer', options: ['unsigned' => true])]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: AlertaEmergencia::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private AlertaEmergencia $alerta;

    #[ORM\Column]
    private DateTimeImmutable $activadaEn;

    /** El usuario de la intranet (su correo), o null si la activó el sistema. */
    #[ORM\Column(length: 180, nullable: true)]
    private ?string $activadaPor;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $terminadaEn = null;

    #[ORM\Column(length: 12, nullable: true)]
    private ?string $comoTermino = null;

    public function __construct(AlertaEmergencia $alerta, DateTimeImmutable $activadaEn, ?string $activadaPor)
    {
        $this->alerta = $alerta;
        $this->activadaEn = $activadaEn;
        $this->activadaPor = $activadaPor;
    }

    public function getId(): ?int { return $this->id; }
    public function getAlerta(): AlertaEmergencia { return $this->alerta; }
    public function getActivadaEn(): DateTimeImmutable { return $this->activadaEn; }
    public function getActivadaPor(): ?string { return $this->activadaPor; }
    public function getTerminadaEn(): ?DateTimeImmutable { return $this->terminadaEn; }
    public function getComoTermino(): ?string { return $this->comoTermino; }

    public function terminar(DateTimeImmutable $en, string $como): static
    {
        $this->terminadaEn = $en;
        $this->comoTermino = $como;
        return $this;
    }
}
