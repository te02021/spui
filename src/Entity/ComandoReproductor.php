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
     * Lo que dice el chip de la tarjeta, corto porque es de un renglón:
     * "Reiniciando el programa…" mientras espera, y después el resultado en
     * pocas palabras. El texto completo (getResultado) va en su title y en el
     * modal Ver.
     */
    public function textoChip(int $fallosSeguidos = 0): string
    {
        $tardo = $this->tardoSeg();
        $volvio = 'volvió' . ($tardo !== null ? ' en ' . ($tardo < 60 ? $tardo . ' s' : intdiv($tardo, 60) . ' min') : '');
        $siguen = count($this->problemasDespues ?? []);

        // Enviado y recibido se distinguen (18/12/2026): "Reiniciando…" con
        // un pedido que nunca llegó a la Pi hacía creer que sí se reiniciaba.
        $texto = match (true) {
            $this->estado === self::ENVIADO => 'Esperando que la Pi confirme el reinicio…',
            $this->estado === self::RECIBIDO => 'La Pi lo recibió: reiniciando ' . $this->que() . '…',
            $this->estado === self::VOLVIO => 'Volvió del reinicio: revisando…',
            $this->estado === self::FALLO => 'Reinicio: no se pudo hacer',
            // Sin "recibido": la Pi nunca confirmó el pedido.
            $this->estado === self::SIN_RESPUESTA => $this->recibidoEn === null ? 'Reinicio: la Pi no confirmó el pedido' : 'Reinicio: no volvió en 5 min',
            $siguen > 0 => 'Reinicio: ' . $volvio . ', pero sigue con ' . $siguen . ($siguen === 1 ? ' problema' : ' problemas'),
            default => 'Reinicio: ' . $volvio . ', sin problemas informados',
        };

        // Varios fallidos seguidos: que no parezca el primero.
        return $this->esFallo() && $fallosSeguidos > 1 ? $texto . ' (' . $fallosSeguidos . '.º intento fallido seguido)' : $texto;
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
