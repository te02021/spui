<?php

declare(strict_types=1);

namespace SPUI\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use SPUI\Repository\EventoReproductorRepository;

/**
 * Lo que le pasó a un reproductor, para su Historial (diciembre 2026).
 *
 * Sólo transiciones, no estados repetidos: arrancó, perdió la red, volvió a
 * sincronizar, apagó la pantalla, recibió una alerta… Los anota la propia Pi
 * (spui/eventos.py, los manda en lotes con el heartbeat y los acumula si no
 * hay red) o el CMS (se conectó, se desconectó, se regeneró la clave).
 *
 * ocurridoEn es la hora en que pasó, no en que llegó: un corte de red deja
 * sus eventos en la Pi y llegan todos juntos al volver. La Pi la corrige con
 * la hora del CMS (spui/reloj.py); si no pudo (se reinició sin red y todavía
 * no la confirmó), llega con horaAproximada.
 *
 * uid lo pone la Pi: si el lote llegó pero la respuesta se perdió, lo vuelve
 * a mandar y el índice único evita el duplicado. Los del CMS no llevan.
 *
 * Se borran solos a los SPUI_HISTORIAL_DIAS (90 por defecto), en el
 * mantenimiento.
 */
#[ORM\Entity(repositoryClass: EventoReproductorRepository::class)]
#[ORM\Table(name: 'evento_reproductor')]
#[ORM\Index(name: 'idx_evento_reproductor_ocurrido', columns: ['reproductor_id', 'ocurrido_en'])]
#[ORM\Index(name: 'idx_evento_ocurrido', columns: ['ocurrido_en'])]
#[ORM\UniqueConstraint(name: 'uq_evento_reproductor_uid', columns: ['reproductor_id', 'uid'])]
class EventoReproductor
{
    /** Tipo => cómo se lee en el panel. Los de la Pi y los del CMS. */
    public const TIPOS = [
        'arranque'     => 'Arranque',
        'conexion'     => 'Conexión',
        'red'          => 'Red',
        'servidor'     => 'Servidor',
        'energia'      => 'Energía',
        'pantalla'     => 'Pantalla',
        'reproduccion' => 'Reproducción',
        'temperatura'  => 'Temperatura',
        'alerta'       => 'Alerta',
        'comando'      => 'Comando',
        'diagnostico'  => 'Diagnóstico',
        'clave'        => 'Clave',
    ];

    /** Nivel => cómo se lee. Los mismos tres de los avisos. */
    public const NIVELES = [
        'info'     => 'Informativo',
        'atencion' => 'Atención',
        'urgente'  => 'Urgente',
    ];

    public const ORIGEN_PI  = 'pi';
    public const ORIGEN_CMS = 'cms';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint', options: ['unsigned' => true])]
    private ?string $id = null;

    #[ORM\ManyToOne(targetEntity: Reproductor::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Reproductor $reproductor;

    #[ORM\Column(length: 36, nullable: true)]
    private ?string $uid = null;

    #[ORM\Column(length: 20)]
    private string $tipo;

    #[ORM\Column(length: 10)]
    private string $nivel = 'info';

    /** Completo: el Historial nunca lo recorta (20/12/2026, antes se cortaba a 300). */
    #[ORM\Column(type: 'text')]
    private string $mensaje;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $datos = null;

    #[ORM\Column]
    private DateTimeImmutable $ocurridoEn;

    #[ORM\Column]
    private DateTimeImmutable $recibidoEn;

    #[ORM\Column(options: ['default' => false])]
    private bool $horaAproximada = false;

    #[ORM\Column(length: 3)]
    private string $origen = self::ORIGEN_PI;

    public function __construct()
    {
        $this->recibidoEn = new DateTimeImmutable();
        $this->ocurridoEn = $this->recibidoEn;
    }

    public function getId(): ?string { return $this->id; }

    public function getReproductor(): Reproductor { return $this->reproductor; }
    public function setReproductor(Reproductor $reproductor): static { $this->reproductor = $reproductor; return $this; }

    public function getUid(): ?string { return $this->uid; }
    public function setUid(?string $uid): static { $this->uid = $uid; return $this; }

    public function getTipo(): string { return $this->tipo; }
    public function setTipo(string $tipo): static { $this->tipo = $tipo; return $this; }
    public function etiquetaTipo(): string { return self::TIPOS[$this->tipo] ?? $this->tipo; }

    public function getNivel(): string { return $this->nivel; }
    public function setNivel(string $nivel): static { $this->nivel = $nivel; return $this; }
    public function etiquetaNivel(): string { return self::NIVELES[$this->nivel] ?? $this->nivel; }

    public function getMensaje(): string { return $this->mensaje; }
    public function setMensaje(string $mensaje): static { $this->mensaje = $mensaje; return $this; }

    /** @return array<string, mixed>|null */
    public function getDatos(): ?array { return $this->datos; }
    /** @param array<string, mixed>|null $datos */
    public function setDatos(?array $datos): static { $this->datos = $datos ?: null; return $this; }

    public function getOcurridoEn(): DateTimeImmutable { return $this->ocurridoEn; }
    public function setOcurridoEn(DateTimeImmutable $ocurridoEn): static { $this->ocurridoEn = $ocurridoEn; return $this; }

    public function getRecibidoEn(): DateTimeImmutable { return $this->recibidoEn; }

    public function isHoraAproximada(): bool { return $this->horaAproximada; }
    public function setHoraAproximada(bool $horaAproximada): static { $this->horaAproximada = $horaAproximada; return $this; }

    public function getOrigen(): string { return $this->origen; }
    public function setOrigen(string $origen): static { $this->origen = $origen; return $this; }
}
