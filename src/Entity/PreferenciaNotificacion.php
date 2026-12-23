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
    /** Días del reporte diario, como los de una regla: bit0 = lunes … bit6 = domingo. 31 = lunes a viernes. */
    public const DIAS_DEFECTO = 31;
    public const HORA_DIARIO_DEFECTO = '07:30';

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

    // ── Correo (etapa 8, decisión de Mateo del 23/12/2026) ─────────────────
    /** El primer filtro: sin esto no le llega ningún correo. De entrada, no. */
    #[ORM\Column(options: ['default' => false])]
    private bool $correoActivo = false;

    /** Desde cuándo: al activarlo no le llega lo que se abrió antes. */
    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $correoActivoDesde = null;

    /** Lo urgente, en el momento (desconexiones y problemas que requieren atención ya). */
    #[ORM\Column(options: ['default' => true])]
    private bool $correoUrgentes = true;

    /** @var array<string, bool>|null Categoría → va al correo; la que falta, sí. */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $categoriasCorreo = null;

    #[ORM\Column(length: 5, options: ['default' => self::HORA_DIARIO_DEFECTO])]
    private string $diarioHora = self::HORA_DIARIO_DEFECTO;

    #[ORM\Column(type: 'smallint', options: ['default' => self::DIAS_DEFECTO])]
    private int $diarioDias = self::DIAS_DEFECTO;

    // ── Reporte semanal (etapa 9): de entrada, sí, los lunes a las 07:30. ──
    #[ORM\Column(options: ['default' => true])]
    private bool $semanalActivo = true;

    /** Día ISO: 1 = lunes … 7 = domingo. */
    #[ORM\Column(type: 'smallint', options: ['default' => 1])]
    private int $semanalDia = 1;

    #[ORM\Column(length: 5, options: ['default' => self::HORA_DIARIO_DEFECTO])]
    private string $semanalHora = self::HORA_DIARIO_DEFECTO;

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

    public function isCorreoActivo(): bool { return $this->correoActivo; }
    public function getCorreoActivoDesde(): ?DateTimeImmutable { return $this->correoActivoDesde; }

    /** Al pasar de No a Sí se anota cuándo: desde ahí empieza a recibir. */
    public function setCorreoActivo(?bool $activo): static
    {
        $activo = (bool) $activo;
        if ($activo && !$this->correoActivo) {
            $this->correoActivoDesde = new DateTimeImmutable();
        }
        $this->correoActivo = $activo;
        $this->actualizadoEn = new DateTimeImmutable();
        return $this;
    }

    public function isCorreoUrgentes(): bool { return $this->correoUrgentes; }
    public function setCorreoUrgentes(?bool $si): static { $this->correoUrgentes = (bool) $si; return $this; }

    public function verEnCorreo(string $categoria): bool
    {
        return $this->categoriasCorreo[$categoria] ?? true;
    }

    public function setVerEnCorreo(string $categoria, bool $ver): static
    {
        $this->categoriasCorreo ??= [];
        $this->categoriasCorreo[$categoria] = $ver;
        return $this;
    }

    public function getDiarioHora(): string { return $this->diarioHora; }

    /** Acepta null y lo ignora (el form mapea antes de validar); guarda «HH:MM». */
    public function setDiarioHora(?string $hora): static
    {
        if ($hora !== null && preg_match('/^([01]\d|2[0-3]):[0-5]\d/', $hora) === 1) {
            $this->diarioHora = substr($hora, 0, 5);
        }
        return $this;
    }

    /** @return list<int> días ISO (1 = lunes … 7 = domingo) */
    public function getDiarioDias(): array
    {
        return array_values(array_filter(range(1, 7), fn(int $d) => ($this->diarioDias & (1 << ($d - 1))) !== 0));
    }

    /** @param list<int> $dias ISO (1 = lunes … 7 = domingo) */
    public function setDiarioDias(array $dias): static
    {
        $mascara = 0;
        foreach ($dias as $d) {
            if ($d >= 1 && $d <= 7) {
                $mascara |= 1 << ($d - 1);
            }
        }
        $this->diarioDias = $mascara;
        return $this;
    }

    public function isSemanalActivo(): bool { return $this->semanalActivo; }
    public function setSemanalActivo(?bool $si): static { $this->semanalActivo = (bool) $si; return $this; }

    public function getSemanalDia(): int { return $this->semanalDia; }
    /** Acepta null y lo ignora (el form mapea antes de validar). */
    public function setSemanalDia(?int $dia): static
    {
        if ($dia !== null && $dia >= 1 && $dia <= 7) {
            $this->semanalDia = $dia;
        }
        return $this;
    }

    public function getSemanalHora(): string { return $this->semanalHora; }
    public function setSemanalHora(?string $hora): static
    {
        if ($hora !== null && preg_match('/^([01]\d|2[0-3]):[0-5]\d/', $hora) === 1) {
            $this->semanalHora = substr($hora, 0, 5);
        }
        return $this;
    }

    public function tocaDiarioEl(int $diaIso): bool { return ($this->diarioDias & (1 << ($diaIso - 1))) !== 0; }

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
