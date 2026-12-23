<?php

declare(strict_types=1);

namespace SPUI\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use SPUI\Repository\EnvioCorreoRepository;

/**
 * Un correo de avisos a un usuario (diciembre 2026, etapa 8): lo urgente de un
 * aviso, o el reporte diario de un día. Uno solo por (usuario, tipo, clave),
 * así que no se repite aunque el proceso se reinicie. Un fallo queda con su
 * error y se reintenta en el ciclo siguiente, hasta MAX_INTENTOS.
 */
#[ORM\Entity(repositoryClass: EnvioCorreoRepository::class)]
#[ORM\Table(name: 'envio_correo')]
#[ORM\UniqueConstraint(name: 'uniq_envio_correo', columns: ['usuario_id', 'tipo', 'clave'])]
#[ORM\Index(name: 'idx_envio_correo_actualizado', columns: ['actualizado_en'])]
class EnvioCorreo
{
    public const URGENTE = 'urgente';
    public const DIARIO  = 'diario';
    public const SEMANAL = 'semanal';

    public const ENVIADO = 'enviado';
    public const ERROR   = 'error';

    public const MAX_INTENTOS = 3;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer', options: ['unsigned' => true])]
    private ?int $id = null;

    #[ORM\Column]
    private int $usuarioId;

    #[ORM\Column(length: 20)]
    private string $tipo;

    /** «aviso:123» para lo urgente, «2026-12-23» para el diario, «2026-W52» para el semanal. */
    #[ORM\Column(length: 64)]
    private string $clave;

    #[ORM\Column(length: 10)]
    private string $estado = self::ERROR;

    #[ORM\Column(type: 'smallint')]
    private int $intentos = 0;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $error = null;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $enviadoEn = null;

    #[ORM\Column]
    private DateTimeImmutable $actualizadoEn;

    public function __construct(int $usuarioId, string $tipo, string $clave)
    {
        $this->usuarioId = $usuarioId;
        $this->tipo = $tipo;
        $this->clave = $clave;
        $this->actualizadoEn = new DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getUsuarioId(): int { return $this->usuarioId; }
    public function getTipo(): string { return $this->tipo; }
    public function getClave(): string { return $this->clave; }
    public function getEstado(): string { return $this->estado; }
    public function getIntentos(): int { return $this->intentos; }
    public function getError(): ?string { return $this->error; }
    public function getEnviadoEn(): ?DateTimeImmutable { return $this->enviadoEn; }
    public function getActualizadoEn(): DateTimeImmutable { return $this->actualizadoEn; }

    public function fueEnviado(): bool { return $this->estado === self::ENVIADO; }

    /** Si todavía se puede intentar (no salió y no se agotaron los intentos). */
    public function puedeReintentar(): bool
    {
        return !$this->fueEnviado() && $this->intentos < self::MAX_INTENTOS;
    }

    public function marcarEnviado(): static
    {
        $this->estado = self::ENVIADO;
        $this->intentos++;
        $this->error = null;
        $this->enviadoEn = $this->actualizadoEn = new DateTimeImmutable();
        return $this;
    }

    public function marcarError(string $error): static
    {
        $this->estado = self::ERROR;
        $this->intentos++;
        $this->error = mb_substr($error, 0, 2000);
        $this->actualizadoEn = new DateTimeImmutable();
        return $this;
    }
}
