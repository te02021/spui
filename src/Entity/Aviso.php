<?php

declare(strict_types=1);

namespace SPUI\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use SPUI\Repository\AvisoRepository;

/**
 * Un aviso del panel (diciembre 2026, etapa 4 de las notificaciones).
 *
 * Lo abre y lo cierra solo AvisosService::revisar(), con lo que detectan los
 * revisores (src/Service/Avisos/): se abre cuando la condición aparece y se
 * cierra cuando deja de estar. Queda guardado, así un corte a la noche deja
 * rastro. Leído es de cada usuario (AvisoLectura). Es lo que muestra la
 * campana del encabezado, que reemplazó al botón «Avisos» del Dashboard
 * (decisión de Mateo, 21/12/2026).
 */
#[ORM\Entity(repositoryClass: AvisoRepository::class)]
#[ORM\Table(name: 'aviso')]
#[ORM\Index(name: 'idx_aviso_clave_cerrado', columns: ['clave', 'cerrado_en'])]
#[ORM\Index(name: 'idx_aviso_abierto', columns: ['abierto_en'])]
class Aviso
{
    public const URGENTE     = 'urgente';
    public const ATENCION    = 'atencion';
    public const INFORMATIVO = 'informativo';

    public const NIVELES = [
        self::URGENTE     => 'Urgente',
        self::ATENCION    => 'Atención',
        self::INFORMATIVO => 'Informativo',
    ];

    /**
     * Las 10 categorías de los ajustes de notificaciones, en su orden.
     * Agrupadas por sección del menú (decisión de Mateo, 22/12/2026): en
     * «Programación» van los vencimientos de una regla y la regla que no llega
     * a ninguna pantalla; en «Contenidos y QR», lo que vence de los dos.
     */
    public const CATEGORIAS = [
        'conexion'      => 'Conexión de reproductores',
        'sin_contenido' => 'Pantallas sin contenido',
        'rendimiento'   => 'Temperatura y rendimiento',
        'problemas_pi'  => 'Problemas que informa la Pi',
        'seguridad'     => 'Seguridad',
        'sistema'       => 'Sistema',
        'programacion'  => 'Programación',
        'contenidos'    => 'Contenidos y QR',
        'alertas'       => 'Alertas',
        'acciones'      => 'Acciones remotas',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer', options: ['unsigned' => true])]
    private ?int $id = null;

    /** Qué revisor lo abrió: reproductor_desconectado, temperatura_alta… */
    #[ORM\Column(length: 40)]
    private string $tipo;

    #[ORM\Column(length: 20)]
    private string $categoria;

    #[ORM\Column(length: 12)]
    private string $nivel;

    /** Identifica la situación: no se abren dos con la misma clave a la vez (reproductor_desconectado:17). */
    #[ORM\Column(length: 120)]
    private string $clave;

    #[ORM\Column(length: 30, nullable: true)]
    private ?string $entidadTipo = null;

    #[ORM\Column(nullable: true)]
    private ?int $entidadId = null;

    #[ORM\Column(nullable: true)]
    private ?int $edificioId = null;

    #[ORM\Column(type: 'text')]
    private string $titulo;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $detalle = null;

    /** El enlace, por nombre de ruta y parámetros: se arma con el router, nunca a mano. */
    #[ORM\Column(length: 80, nullable: true)]
    private ?string $ruta = null;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $rutaParametros = null;

    #[ORM\Column]
    private DateTimeImmutable $abiertoEn;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $cerradoEn = null;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $silenciadoEn = null;

    #[ORM\Column(nullable: true)]
    private ?int $silenciadoPorId = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $silenciadoMotivo = null;

    /**
     * Cuándo vence lo que avisa (etapa 6b-2): una regla, un QR o un contenido.
     * Con fecha futura es un «vence pronto»: cada usuario lo ve recién dentro
     * de su anticipación (PreferenciasService::todaviaNo()). Null en los demás.
     */
    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $venceEn = null;

    public function __construct(string $tipo, string $clave, DateTimeImmutable $abiertoEn)
    {
        $this->tipo = $tipo;
        $this->clave = $clave;
        $this->abiertoEn = $abiertoEn;
    }

    public function getId(): ?int { return $this->id; }
    public function getTipo(): string { return $this->tipo; }
    public function getClave(): string { return $this->clave; }

    public function getCategoria(): string { return $this->categoria; }
    public function setCategoria(string $c): static { $this->categoria = $c; return $this; }
    public function etiquetaCategoria(): string { return self::CATEGORIAS[$this->categoria] ?? $this->categoria; }

    public function getNivel(): string { return $this->nivel; }
    public function setNivel(string $n): static { $this->nivel = $n; return $this; }
    public function etiquetaNivel(): string { return self::NIVELES[$this->nivel] ?? $this->nivel; }
    public function esUrgente(): bool { return $this->nivel === self::URGENTE; }

    public function getEntidadTipo(): ?string { return $this->entidadTipo; }
    public function getEntidadId(): ?int { return $this->entidadId; }
    public function setEntidad(?string $tipo, ?int $id): static { $this->entidadTipo = $tipo; $this->entidadId = $id; return $this; }

    public function getEdificioId(): ?int { return $this->edificioId; }
    public function getVenceEn(): ?DateTimeImmutable { return $this->venceEn; }
    public function setVenceEn(?DateTimeImmutable $v): static { $this->venceEn = $v; return $this; }
    public function setEdificioId(?int $id): static { $this->edificioId = $id; return $this; }

    public function getTitulo(): string { return $this->titulo; }
    public function setTitulo(string $t): static { $this->titulo = $t; return $this; }

    public function getDetalle(): ?string { return $this->detalle; }
    public function setDetalle(?string $d): static { $this->detalle = $d; return $this; }

    public function getRuta(): ?string { return $this->ruta; }
    /** @return array<string, mixed> */
    public function getRutaParametros(): array { return $this->rutaParametros ?? []; }
    /** @param array<string, mixed> $parametros */
    public function setEnlace(?string $ruta, array $parametros = []): static
    {
        $this->ruta = $ruta;
        $this->rutaParametros = $parametros ?: null;
        return $this;
    }

    public function getAbiertoEn(): DateTimeImmutable { return $this->abiertoEn; }
    public function getCerradoEn(): ?DateTimeImmutable { return $this->cerradoEn; }
    public function estaAbierto(): bool { return $this->cerradoEn === null; }
    public function cerrar(DateTimeImmutable $en): static { $this->cerradoEn = $en; return $this; }

    public function getSilenciadoEn(): ?DateTimeImmutable { return $this->silenciadoEn; }
    public function getSilenciadoPorId(): ?int { return $this->silenciadoPorId; }
    public function getSilenciadoMotivo(): ?string { return $this->silenciadoMotivo; }
    public function estaSilenciado(): bool { return $this->silenciadoEn !== null; }

    /**
     * Silenciado, para todos (etapa 6a): sale de la campana y de los correos
     * mientras su condición siga; no se reabre por eso. Si se cierra y vuelve
     * a pasar, es un aviso nuevo, sin silenciar. El rastro queda en AvisoSilencio.
     */
    public function silenciar(DateTimeImmutable $en, int $porId, string $motivo): static
    {
        $this->silenciadoEn = $en;
        $this->silenciadoPorId = $porId;
        $this->silenciadoMotivo = $motivo;
        return $this;
    }

    public function quitarSilencio(): static
    {
        $this->silenciadoEn = null;
        $this->silenciadoPorId = null;
        $this->silenciadoMotivo = null;
        return $this;
    }

    /** abierto | silenciado | cerrado: la etiqueta de la tarjeta en la página Avisos. */
    public function estado(): string
    {
        return $this->cerradoEn !== null ? 'cerrado' : ($this->silenciadoEn !== null ? 'silenciado' : 'abierto');
    }

    /** Lo mismo, legible: "12 min", "3 h 5 min", "2 d 4 h" (como el Historial de un reproductor). */
    public function duracionTexto(): string
    {
        return \SPUI\Service\HistorialReproductorService::duracion($this->duracionSeg());
    }

    /** Cuánto lleva abierto, o cuánto duró si ya se cerró, en segundos. */
    public function duracionSeg(?DateTimeImmutable $ahora = null): int
    {
        $fin = $this->cerradoEn ?? $ahora ?? new DateTimeImmutable();
        return max(0, $fin->getTimestamp() - $this->abiertoEn->getTimestamp());
    }
}
