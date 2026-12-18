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
 * El resultado queda en texto para la tarjeta, el modal Ver y el Historial.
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

    #[ORM\Column(length: 300, nullable: true)]
    private ?string $resultado = null;

    /** ok / atencion / urgente: el color del chip y el nivel del evento del Historial. */
    #[ORM\Column(length: 10, nullable: true)]
    private ?string $nivelResultado = null;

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
        $this->resultado = mb_substr($resultado, 0, 300);
        $this->nivelResultado = $nivel;
        return $this;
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
            self::VOLVIO   => 'Volvió' . ($tardo !== null ? ' en ' . ($tardo < 60 ? $tardo . ' s' : intdiv($tardo, 60) . ' min ' . ($tardo % 60) . ' s') : '')
                . '. En un minuto se comparan los problemas de antes y de ahora.',
            default        => (string) $this->resultado,
        };

        return $this->esFallo() && $fallosSeguidos > 1
            ? $texto . ' Es el ' . $fallosSeguidos . '.º intento fallido seguido.'
            : $texto;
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
