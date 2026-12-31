<?php

declare(strict_types=1);

namespace SPUI\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un escaneo de un código QR (diciembre 2026, etapa 9): CodigoQr::usosCount es
 * el total acumulado; esto guarda cuándo, para contar los de una semana en el
 * reporte semanal. Lo inserta CodigoQrController al redirigir; el
 * mantenimiento borra los de más de SPUI_HISTORIAL_DIAS.
 */
#[ORM\Entity]
#[ORM\Table(name: 'escaneo_qr')]
#[ORM\Index(name: 'idx_escaneo_qr_en', columns: ['en'])]
class EscaneoQr
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer', options: ['unsigned' => true])]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: CodigoQr::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private CodigoQr $codigoQr;

    #[ORM\Column]
    private DateTimeImmutable $en;

    public function __construct(CodigoQr $codigoQr, DateTimeImmutable $en)
    {
        $this->codigoQr = $codigoQr;
        $this->en = $en;
    }

    public function getId(): ?int { return $this->id; }
    public function getCodigoQr(): CodigoQr { return $this->codigoQr; }
    public function getEn(): DateTimeImmutable { return $this->en; }
}
