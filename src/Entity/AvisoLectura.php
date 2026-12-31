<?php

declare(strict_types=1);

namespace SPUI\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use SPUI\Repository\AvisoLecturaRepository;

/**
 * Que un usuario leyó un aviso (diciembre 2026). Leído es de cada uno: si
 * uno lo marca, a otro le sigue apareciendo sin leer. El usuario es el de la
 * intranet (Shared\Entity\User, otra base): se guarda sólo su id.
 */
#[ORM\Entity(repositoryClass: AvisoLecturaRepository::class)]
#[ORM\Table(name: 'aviso_lectura')]
#[ORM\UniqueConstraint(name: 'uniq_aviso_lectura', columns: ['aviso_id', 'usuario_id'])]
#[ORM\Index(name: 'idx_aviso_lectura_usuario', columns: ['usuario_id'])]
class AvisoLectura
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer', options: ['unsigned' => true])]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Aviso::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Aviso $aviso;

    #[ORM\Column]
    private int $usuarioId;

    #[ORM\Column]
    private DateTimeImmutable $leidoEn;

    public function __construct(Aviso $aviso, int $usuarioId)
    {
        $this->aviso = $aviso;
        $this->usuarioId = $usuarioId;
        $this->leidoEn = new DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getAviso(): Aviso { return $this->aviso; }
    public function getUsuarioId(): int { return $this->usuarioId; }
    public function getLeidoEn(): DateTimeImmutable { return $this->leidoEn; }
}
