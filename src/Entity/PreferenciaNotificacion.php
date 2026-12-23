<?php

declare(strict_types=1);

namespace SPUI\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use SPUI\Repository\PreferenciaNotificacionRepository;

/**
 * Las preferencias de avisos de un usuario (diciembre 2026, etapa 5 de las
 * notificaciones). Una fila por usuario de la intranet; sin fila, valen los
 * valores por defecto: todo en la campana, de todos los edificios.
 *
 * Por decisión de Mateo (22/12/2026), sólo lo que funciona hoy: qué
 * categorías ve en la campana y de qué edificios. Lo de los vencimientos y el
 * correo se suma en su etapa, cuando existe.
 */
#[ORM\Entity(repositoryClass: PreferenciaNotificacionRepository::class)]
#[ORM\Table(name: 'preferencia_notificacion')]
#[ORM\UniqueConstraint(name: 'uniq_preferencia_usuario', columns: ['usuario_id'])]
class PreferenciaNotificacion
{
    public const ANTICIPACION_DEFECTO = 7;
    public const ANTICIPACION_MAXIMA = 30;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer', options: ['unsigned' => true])]
    private ?int $id = null;

    /** El usuario de la intranet (Shared\Entity\User, otra base). */
    #[ORM\Column]
    private int $usuarioId;

    /** @var array<string, bool>|null Por categoría (Aviso::CATEGORIAS), si se ve en la campana. Sin dato: sí. */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $categoriasPanel = null;

    /** @var list<int>|null Ids de edificio; vacío o null: todos. */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $ambitoEdificios = null;

    /** Días antes de que venza una regla, un QR o un contenido en que aparece su aviso (etapa 6b-2). */
    #[ORM\Column(type: 'smallint', options: ['default' => self::ANTICIPACION_DEFECTO])]
    private int $anticipacionDias = self::ANTICIPACION_DEFECTO;

    #[ORM\Column]
    private DateTimeImmutable $actualizadoEn;

    public function __construct(int $usuarioId)
    {
        $this->usuarioId = $usuarioId;
        $this->actualizadoEn = new DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getUsuarioId(): int { return $this->usuarioId; }
    public function getActualizadoEn(): DateTimeImmutable { return $this->actualizadoEn; }

    public function getAnticipacionDias(): int { return $this->anticipacionDias; }

    /** Acepta null y lo ignora: el form mapea antes de validar (docs/archivo/auditorias.md §3.2). */
    public function setAnticipacionDias(?int $dias): static
    {
        if ($dias !== null) {
            $this->anticipacionDias = max(1, min(self::ANTICIPACION_MAXIMA, $dias));
            $this->actualizadoEn = new DateTimeImmutable();
        }
        return $this;
    }

    public function verEnCampana(string $categoria): bool
    {
        return $this->categoriasPanel[$categoria] ?? true;
    }

    public function setVerEnCampana(string $categoria, bool $ver): static
    {
        $this->categoriasPanel ??= [];
        $this->categoriasPanel[$categoria] = $ver;
        $this->actualizadoEn = new DateTimeImmutable();
        return $this;
    }

    /** @return list<int> vacío: todos los edificios */
    public function getAmbitoEdificios(): array
    {
        return array_values(array_map('intval', $this->ambitoEdificios ?? []));
    }

    public function todosLosEdificios(): bool
    {
        return $this->getAmbitoEdificios() === [];
    }

    /** @param list<int> $ids vacío: todos */
    public function setAmbitoEdificios(array $ids): static
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $this->ambitoEdificios = $ids ?: null;
        $this->actualizadoEn = new DateTimeImmutable();
        return $this;
    }
}
