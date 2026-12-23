<?php

declare(strict_types=1);

namespace SPUI\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use SPUI\Repository\ComandoReproductorRepository;

/**
 * Un reinicio pedido desde el CMS y su resultado (diciembre 2026, etapa 2).
 *
 * Recorrido del estado:
 *
 *   enviado  → el CMS lo publicó (spui/comandos/reproductor/{id}, QoS 1)
 *   recibido → la Pi avisó que lo tiene (evento "comando" de su Historial)
 *   volvio   → la Pi arrancó con este comando_id (evento "arranque")
 *   completado → al minuto de volver, se compararon los problemas de antes y
 *              de después (decisión de Mateo, 18/12/2026: el primer heartbeat
 *              sale antes de que la Pi termine de detectar la pantalla)
 *   sin_respuesta → a los 5 minutos no había vuelto (lo revisa el mantenimiento)
 *   fallo    → la Pi no pudo reiniciarse (por ejemplo, le faltan las unidades
 *              spui-reiniciar de systemd)
 *
 * El resultado queda en texto, completo, para el modal del reinicio, el modal
 * Ver y el Historial. En el listado sólo se ve un chip (chipVisible()): en
 * curso, o con un problema que nadie marcó como visto (20/12/2026, pedido de
 * Mateo: el aviso fijo en la tarjeta la sobrecargaba).
 */
#[ORM\Entity(repositoryClass: ComandoReproductorRepository::class)]
#[ORM\Table(name: 'comando_reproductor')]
#[ORM\Index(name: 'idx_comando_reproductor_pedido', columns: ['reproductor_id', 'pedido_en'])]
#[ORM\Index(name: 'idx_comando_estado', columns: ['estado'])]
class ComandoReproductor
{
    public const PROGRAMA = 'reiniciar_programa';
    public const EQUIPO   = 'reiniciar_equipo';

    public const ENVIADO       = 'enviado';
    public const RECIBIDO      = 'recibido';
    public const VOLVIO        = 'volvio';
    public const COMPLETADO    = 'completado';
    public const SIN_RESPUESTA = 'sin_respuesta';
    public const FALLO         = 'fallo';

    /** Los que todavía esperan algo de la Pi: mientras haya uno, no se puede pedir otro. */
    public const EN_CURSO = [self::ENVIADO, self::RECIBIDO, self::VOLVIO];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer', options: ['unsigned' => true])]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Reproductor::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Reproductor $reproductor;

    #[ORM\Column(length: 20)]
    private string $accion;

    /** Quién lo pidió (el correo de la intranet). */
    #[ORM\Column(length: 180, nullable: true)]
    private ?string $pedidoPor = null;

    #[ORM\Column]
    private DateTimeImmutable $pedidoEn;

    #[ORM\Column(length: 15)]
    private string $estado = self::ENVIADO;

    /** @var list<string> Lo que informaba la Pi al pedirlo. */
    #[ORM\Column(type: 'json')]
    private array $problemasAntes = [];

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $recibidoEn = null;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $volvioEn = null;

    /** @var list<string>|null Lo que informaba al minuto de volver. */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $problemasDespues = null;

    /** Completo, nunca recortado (antes se cortaba a 300 y los problemas a 90 con "…"). */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $resultado = null;

    /** ok / atencion / urgente: el color del chip y el nivel del evento del Historial. */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $nivelResultado = null;

    /** Cuándo alguien tocó "Entendido" en un resultado con problemas: desde ahí el chip no se muestra. */
    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $vistoEn = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $vistoPor = null;

    public function __construct(Reproductor $reproductor, string $accion)
    {
        $this->reproductor = $reproductor;
        $this->accion = $accion;
        $this->pedidoEn = new DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getReproductor(): Reproductor { return $this->reproductor; }
    public function getAccion(): string { return $this->accion; }
    public function esEquipo(): bool { return $this->accion === self::EQUIPO; }

    /** "el programa" / "el equipo", para armar los textos. */
    public function que(): string { return $this->esEquipo() ? 'el equipo' : 'el programa'; }

    public function getPedidoPor(): ?string { return $this->pedidoPor; }
    public function setPedidoPor(?string $pedidoPor): static { $this->pedidoPor = $pedidoPor; return $this; }

    public function getPedidoEn(): DateTimeImmutable { return $this->pedidoEn; }

    public function getEstado(): string { return $this->estado; }
    public function setEstado(string $estado): static { $this->estado = $estado; return $this; }
    public function enCurso(): bool { return in_array($this->estado, self::EN_CURSO, true); }

    /** @return list<string> */
    public function getProblemasAntes(): array { return $this->problemasAntes; }
    /** @param list<string> $p */
    public function setProblemasAntes(array $p): static { $this->problemasAntes = array_values($p); return $this; }

    public function getRecibidoEn(): ?DateTimeImmutable { return $this->recibidoEn; }
    public function setRecibidoEn(?DateTimeImmutable $t): static { $this->recibidoEn = $t; return $this; }

    public function getVolvioEn(): ?DateTimeImmutable { return $this->volvioEn; }
    public function setVolvioEn(?DateTimeImmutable $t): static { $this->volvioEn = $t; return $this; }

    /** @return list<string>|null */
    public function getProblemasDespues(): ?array { return $this->problemasDespues; }
    /** @param list<string>|null $p */
    public function setProblemasDespues(?array $p): static { $this->problemasDespues = $p === null ? null : array_values($p); return $this; }

    public function getResultado(): ?string { return $this->resultado; }
    public function getNivelResultado(): ?string { return $this->nivelResultado; }

    /** Vuelve a esperar a la Pi (la confirmación llegó después de darlo por perdido). */
    public function reabrir(string $estado): static
    {
        $this->estado = $estado;
        $this->resultado = null;
        $this->nivelResultado = null;
        $this->vistoEn = null;
        $this->vistoPor = null;
        return $this;
    }

    public function getVistoEn(): ?DateTimeImmutable { return $this->vistoEn; }
    public function getVistoPor(): ?string { return $this->vistoPor; }

    /** Terminó con algo que alguien tiene que ver: un problema nuevo, sin confirmar, sin volver o sin poder hacerse. */
    public function terminoConProblema(): bool
    {
        return !$this->enCurso() && $this->nivelResultado !== null && $this->nivelResultado !== 'ok';
    }

    /** Si "Entendido" tiene algo que marcar. */
    public function puedeMarcarVisto(): bool
    {
        return $this->terminoConProblema() && $this->vistoEn === null;
    }

    public function marcarVisto(?string $por): static
    {
        $this->vistoEn = new DateTimeImmutable();
        $this->vistoPor = $por;
        return $this;
    }

    /** Terminó sin que el reinicio se pudiera confirmar: no respondió, no volvió o no se pudo. */
    public function esFallo(): bool
    {
        return in_array($this->estado, [self::SIN_RESPUESTA, self::FALLO], true);
    }

    public function terminar(string $estado, string $resultado, string $nivel): static
    {
        $this->estado = $estado;
        $this->resultado = $resultado;
        $this->nivelResultado = $nivel;
        return $this;
    }

    // ── Los problemas de antes y de después (criterio del 20/12/2026) ──────
    // Un problema que ya estaba antes del reinicio no lo causó el reinicio (el
    // TV sin HDMI-CEC, por ejemplo): no pone el resultado en ámbar. Se
    // compara el texto sin espacios de más ni el punto final.

    /** @return list<string> los que aparecieron después del reinicio */
    public function problemasNuevos(): array
    {
        return $this->problemasDespues === null ? [] : self::restar($this->problemasDespues, $this->problemasAntes);
    }

    /** @return list<string> los que estaban antes y siguen */
    public function problemasQueSiguen(): array
    {
        if ($this->problemasDespues === null) {
            return [];
        }
        $antes = array_map([self::class, 'normalizar'], $this->problemasAntes);
        return array_values(array_filter($this->problemasDespues, static fn(string $p) => in_array(self::normalizar($p), $antes, true)));
    }

    /** @return list<string> los que estaban antes y ya no */
    public function problemasResueltos(): array
    {
        return $this->problemasDespues === null ? [] : self::restar($this->problemasAntes, $this->problemasDespues);
    }

    /**
     * @param list<string> $de
     * @param list<string> $menos
     * @return list<string>
     */
    private static function restar(array $de, array $menos): array
    {
        $menos = array_map([self::class, 'normalizar'], $menos);
        return array_values(array_filter($de, static fn(string $p) => !in_array(self::normalizar($p), $menos, true)));
    }

    private static function normalizar(string $p): string
    {
        return rtrim(trim(preg_replace('/\s+/u', ' ', $p) ?? $p), '.');
    }

    // ── El chip del listado ─────────────────────────────────────────────────

    /** En curso, o terminado con un problema que nadie marcó como visto. */
    public function chipVisible(): bool
    {
        return $this->enCurso() || $this->puedeMarcarVisto();
    }

    public function chipEtiqueta(): string
    {
        if ($this->enCurso()) {
            return 'Reinicio en curso';
        }
        return match ($this->estado) {
            self::SIN_RESPUESTA => $this->recibidoEn === null && $this->volvioEn === null ? 'Reinicio sin confirmar' : 'Reinicio: no volvió',
            self::FALLO         => 'Reinicio: no se pudo',
            default             => 'Reinicio con problemas',
        };
    }

    /** is-curso mientras espera; si no, el color del resultado. */
    public function chipClase(): string
    {
        return $this->enCurso() ? 'is-curso' : $this->claseChip();
    }

    /** Segundos desde que se pidió hasta que volvió, o null. */
    public function tardoSeg(): ?int
    {
        return $this->volvioEn !== null ? max(0, $this->volvioEn->getTimestamp() - $this->pedidoEn->getTimestamp()) : null;
    }

    /**
     * El aviso de la tarjeta y del modal Ver (18/12/2026, reemplaza al chip:
     * el texto va completo, en los renglones que haga falta, nunca recortado).
     */
    public function avisoTitulo(): string
    {
        return 'Reinicio ' . ($this->esEquipo() ? 'del equipo' : 'del programa')
            . ' · pedido el ' . $this->pedidoEn->format('d/m') . ' a las ' . $this->pedidoEn->format('H:i')
            . ($this->pedidoPor ? ' por ' . $this->pedidoPor : '');
    }

    public function avisoTexto(int $fallosSeguidos = 0): string
    {
        $tardo = $this->tardoSeg();
        $texto = match ($this->estado) {
            self::ENVIADO  => 'Esperando que la Pi confirme el pedido. Lo hace en segundos; si en un minuto no lo confirma, se avisa acá.',
            self::RECIBIDO => 'La Pi lo recibió y se está reiniciando. La pantalla queda en negro '
                . ($this->esEquipo() ? 'alrededor de un minuto.' : 'unos 15 segundos.'),
            self::VOLVIO   => 'Volvió' . ($tardo !== null ? ' en ' . self::segundos($tardo) : '')
                . '. En un minuto se comparan los problemas de antes y de ahora.',
            default        => (string) $this->resultado,
        };

        return $this->esFallo() && $fallosSeguidos > 1
            ? $texto . ' Es el ' . $fallosSeguidos . '.º intento fallido seguido.'
            : $texto;
    }

    /** "12 s", "1 min 5 s": cuánto tardó en volver, para el modal. */
    public function tardoTexto(): ?string
    {
        $tardo = $this->tardoSeg();
        return $tardo === null ? null : self::segundos($tardo);
    }

    /** "12 s", "5 min 26 s", "2 h 5 min": el mismo texto en el modal, el aviso y el Historial. */
    private static function segundos(int $s): string
    {
        if ($s >= 3600) {
            $m = intdiv($s % 3600, 60);
            return intdiv($s, 3600) . ' h' . ($m ? ' ' . $m . ' min' : '');
        }
        return $s < 60 ? $s . ' s' : intdiv($s, 60) . ' min' . ($s % 60 ? ' ' . ($s % 60) . ' s' : '');
    }

    /**
     * Los pasos mientras está en curso: [etiqueta, 'hecho'|'actual'|'pendiente'].
     *
     * @return list<array{0: string, 1: string}>
     */
    public function pasos(): array
    {
        $actual = match ($this->estado) {
            self::ENVIADO => 1,
            self::RECIBIDO => 2,
            self::VOLVIO => 3,
            default => 4,
        };
        $pasos = [];
        foreach (['Pedido', 'La Pi lo recibió', 'Volvió', 'Revisado'] as $i => $etiqueta) {
            $pasos[] = [$etiqueta, $i < $actual ? 'hecho' : ($i === $actual ? 'actual' : 'pendiente')];
        }
        return $pasos;
    }

    /** is-ok / is-aviso / is-grave, como las etiquetas de los listados; '' mientras espera. */
    public function claseChip(): string
    {
        return match ($this->nivelResultado) {
            'ok'       => 'is-ok',
            'atencion' => 'is-aviso',
            'urgente'  => 'is-grave',
            default    => '',
        };
    }
}
