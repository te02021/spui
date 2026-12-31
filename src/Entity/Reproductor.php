<?php

declare(strict_types=1);

namespace SPUI\Entity;

use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use SPUI\Enum\EstadoConexion;
use SPUI\Repository\ReproductorRepository;

#[ORM\Entity(repositoryClass: ReproductorRepository::class)]
#[ORM\Table(name: 'reproductor')]
class Reproductor
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer', options: ['unsigned' => true])]
    private ?int $id = null;

    #[ORM\Column(length: 100)]
    private string $hostname;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $versionFirmware = null;

    /**
     * Tamaño total del disco de la Pi, que manda con su telemetría desde el
     * 29/10/2026. Va acá y no en cada lectura: casi nunca cambia. Lo usa el
     * indicador circular de disco (% usado). Null hasta la primera lectura.
     */
    #[ORM\Column(type: 'integer', nullable: true, options: ['unsigned' => true])]
    private ?int $discoTotalMb = null;

    /** SHA-256 de la API key generada — nunca se almacena la key en claro */
    #[ORM\Column(length: 64)]
    private string $apiKeyHash;

    /**
     * Hash de la clave anterior a la última regeneración (tarea 1.4), vigente
     * por un margen corto. Permite distinguir "alguien probando claves al
     * azar" de "esta Pi concreta todavía tiene la clave vieja en su .env" —
     * exactamente lo que costó una tarde entera diagnosticar el 11/08, cuando
     * lo único visible era un 401 genérico. Ver ReproductorAuthService.
     */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $apiKeyHashAnterior = null;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $apiKeyHashAnteriorVenceEn = null;

    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $ultimoHeartbeat = null;

    /** Cuándo pidió el sync por última vez (lo registra SyncController::sync). */
    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $ultimoSync = null;

    /**
     * Cada cuántos minutos sincroniza la Pi por su cuenta. Es el respaldo:
     * los cambios del CMS le llegan al instante por sync_ahora. Pero también
     * fija cuánto puede tardar en arrancar una programación, porque la Pi
     * sólo conoce lo que el CMS le dice que va ahora. Entero, 1 o más, sin
     * tope (decisión de Mateo, 10/10/2026); el CMS lo manda en el sync.
     */
    #[ORM\Column(type: 'integer', options: ['unsigned' => true, 'default' => self::INTERVALO_SYNC_DEFECTO_MIN])]
    private int $intervaloSyncMin = self::INTERVALO_SYNC_DEFECTO_MIN;

    /**
     * Cuándo se dio de alta (21/12/2026). Para el aviso «nunca dio señal»,
     * que espera una hora: recién dado de alta, todavía no se instaló. Los
     * anteriores a esa fecha no la tienen (null) y cuentan como viejos.
     */
    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $creadoEn = null;

    public const INTERVALO_SYNC_DEFECTO_MIN = 5;
    /** Tope de la columna (entero sin signo de 32 bits): unos 8000 años. */
    public const INTERVALO_SYNC_MAXIMO_MIN = 4294967295;

    #[ORM\Column(enumType: EstadoConexion::class)]
    private EstadoConexion $estadoConexion = EstadoConexion::SinRegistrar;

    /**
     * Cuándo llegó el último aviso de caída del Last Will de MQTT (tarea 1.3),
     * o null si no hay ninguno pendiente.
     *
     * NO lo consulta estadoCalculado() (ver el docblock de ese método): un
     * aviso de caída, solo, no fuerza "Desconectado" — es demasiado propenso
     * a falsos positivos por un blip de red. Sigue guardándose (vía
     * marcarLwtOffline()) por si en el futuro se lo quiere mostrar como señal
     * aparte ("posible problema de red, sin confirmar"), disponible vía
     * getLwtOfflineDesde().
     *
     * El aviso de RECONEXIÓN ({"estado":"online"}), en cambio, sí pesa —
     * pero no acá: llama directo a registrarHeartbeat(), tratándolo como una
     * prueba de vida más, igual que un heartbeat HTTP. Confirmar que algo
     * volvió es seguro acelerarlo; sospechar que algo se cayó no lo es —
     * misma asimetría que documenta marcarLwtOffline().
     */
    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $lwtOfflineDesde = null;

    /**
     * Problemas que el propio reproductor detecta y reporta en cada heartbeat.
     *
     * Existe para que nada falle en silencio: un equipo puede estar conectado y
     * sincronizando, pero sin mostrar nada en pantalla (por ejemplo si VLC no
     * encuentra el entorno gráfico). Sin esto, la única forma de enterarse era
     * entrar por SSH a leer el journal.
     *
     * Formato: lista de strings ya redactados para el operador.
     * Vacío = el reproductor no reporta problemas.
     *
     * @var string[]
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $diagnostico = null;

    /** Cuándo se recibió el último diagnóstico (para no mostrar avisos viejos). */
    #[ORM\Column(nullable: true)]
    private ?DateTimeImmutable $diagnosticoEn = null;

    #[ORM\OneToMany(mappedBy: 'reproductor', targetEntity: Pantalla::class)]
    private Collection $pantallas;

    #[ORM\OneToMany(mappedBy: 'reproductor', targetEntity: Telemetria::class)]
    private Collection $telemetrias;

    public function __construct()
    {
        $this->pantallas   = new ArrayCollection();
        $this->telemetrias = new ArrayCollection();
        $this->creadoEn    = new DateTimeImmutable();
    }

    public function getCreadoEn(): ?DateTimeImmutable { return $this->creadoEn; }

    public function getId(): ?int { return $this->id; }

    public function getHostname(): string { return $this->hostname; }
    public function setHostname(string $hostname): static { $this->hostname = $hostname; return $this; }

    public function getVersionFirmware(): ?string { return $this->versionFirmware; }
    public function setVersionFirmware(?string $v): static { $this->versionFirmware = $v; return $this; }

    public function getDiscoTotalMb(): ?int { return $this->discoTotalMb; }
    public function setDiscoTotalMb(?int $mb): static { $this->discoTotalMb = $mb; return $this; }

    public function getApiKeyHash(): string { return $this->apiKeyHash; }
    public function setApiKeyHash(string $hash): static { $this->apiKeyHash = $hash; return $this; }

    public function getUltimoHeartbeat(): ?DateTimeImmutable { return $this->ultimoHeartbeat; }

    public function getUltimoSync(): ?DateTimeImmutable { return $this->ultimoSync; }
    public function registrarSync(DateTimeImmutable $cuando): static { $this->ultimoSync = $cuando; return $this; }

    public function getIntervaloSyncMin(): int { return $this->intervaloSyncMin; }
    /** Acepta null y lo ignora: el form mapea antes de validar (ver docs/archivo/auditorias.md §3.2). */
    public function setIntervaloSyncMin(?int $minutos): static
    {
        if ($minutos !== null) {
            $this->intervaloSyncMin = max(1, min(self::INTERVALO_SYNC_MAXIMO_MIN, $minutos));
        }
        return $this;
    }

    /** Cuándo debería volver a sincronizar por su cuenta, o null si nunca sincronizó. */
    public function proximoSyncEstimado(): ?DateTimeImmutable
    {
        if ($this->ultimoSync === null) {
            return null;
        }
        // Con intervalos enormes, sumar minutos a la fecha desborda: se acota.
        $minutos = min($this->intervaloSyncMin, 100 * 365 * 24 * 60);
        return $this->ultimoSync->modify("+{$minutos} minutes");
    }

    /**
     * Registra prueba de vida del reproductor — llamado tanto por el
     * heartbeat HTTP (cada 60s, SyncController) como por MqttSubscribeCommand
     * al recibir {"estado":"online"} del broker (la Pi lo publica apenas
     * reconecta, sin esperar su próximo heartbeat programado — ver
     * mqtt_listener.py::_on_connect). Cualquiera de los dos canales que
     * llegue primero cuenta: no tiene sentido esperar al heartbeat HTTP si
     * el aviso de MQTT ya demostró que el equipo está vivo, y es varias
     * decenas de segundos más rápido en el caso típico de una reconexión.
     */
    public function registrarHeartbeat(): static
    {
        $this->ultimoHeartbeat = new DateTimeImmutable();
        $this->estadoConexion  = EstadoConexion::Conectado;
        $this->lwtOfflineDesde = null;
        return $this;
    }

    /** @return string[] */
    public function getDiagnostico(): array { return $this->diagnostico ?? []; }

    /** @param string[] $problemas Lista vacía = el reproductor está sano. */
    public function setDiagnostico(array $problemas): static
    {
        // Se normaliza a null cuando no hay nada que reportar, para poder
        // distinguir "sin problemas" de "nunca reportó" (columna nullable).
        $limpios = array_values(array_filter(array_map('trim', $problemas)));

        $this->diagnostico   = $limpios !== [] ? $limpios : null;
        $this->diagnosticoEn = new DateTimeImmutable();

        return $this;
    }

    public function getDiagnosticoEn(): ?DateTimeImmutable { return $this->diagnosticoEn; }

    /** True si el reproductor reportó algún problema en su último heartbeat. */
    public function tieneProblemas(): bool
    {
        return $this->diagnostico !== null && $this->diagnostico !== [];
    }

    public function getEstadoConexion(): EstadoConexion { return $this->estadoConexion; }
    public function setEstadoConexion(EstadoConexion $e): static { $this->estadoConexion = $e; return $this; }

    /**
     * Estado de conexión DERIVADO del último heartbeat.
     *
     * Esta es la fuente de verdad, no la columna estado_conexion.
     *
     * El problema del campo persistido: registrarHeartbeat() sólo sabe escribir
     * "conectado", así que pasar a "desconectado" dependía de que un comando
     * externo corriera y lo notara. Si ese cron no estaba agendado —que fue el
     * caso durante meses— un equipo apagado figuraba conectado indefinidamente,
     * y el panel mentía sin que nada lo delatara.
     *
     * Calculándolo, el dato no puede quedar obsoleto: se deduce de la última
     * marca de tiempo cada vez que se lo consulta. La columna se mantiene
     * sincronizada por compatibilidad (consultas SQL, la API REST), pero para
     * mostrar en pantalla siempre gana este método.
     *
     * Depende SÓLO del heartbeat HTTP, sin mirar el LWT de MQTT
     * (getLwtOfflineDesde() / marcarLwtOffline()) — se probó dándole prioridad
     * al LWT (más rápido, ~90s de keepalive, contra hasta 150s del heartbeat)
     * y generaba el problema inverso: un blip de red (no una caída real)
     * dejaba el equipo calculado como "Desconectado" durante esa ventana,
     * aunque el heartbeat siguiera perfecto — y como esto alimenta tanto el
     * badge visual como el bloqueo de acciones administrativas (ver
     * AlcanceReproductorService::idsOfflineDeUnaVez()), las dos cosas podían
     * quedar en desacuerdo entre sí (una decía una cosa, la otra hacía otra).
     * Con una sola señal para las dos, nunca más se pueden contradecir: el
     * costo es perder la detección rápida del LWT a favor de la, más lenta
     * pero más estable, del heartbeat.
     *
     * @param int $umbralSegundos Ver spui_umbral_conexion_default en services.yaml.
     */
    public function estadoCalculado(int $umbralSegundos): EstadoConexion
    {
        // Sin ningún heartbeat el equipo nunca se comunicó: no está
        // "desconectado" (eso implica que alguna vez estuvo conectado), sino
        // que todavía no se registró.
        if ($this->ultimoHeartbeat === null) {
            return EstadoConexion::SinRegistrar;
        }

        $limite = new DateTimeImmutable(sprintf('-%d seconds', $umbralSegundos));

        return $this->ultimoHeartbeat > $limite
            ? EstadoConexion::Conectado
            : EstadoConexion::Desconectado;
    }

    /** Segundos transcurridos desde el último heartbeat, o null si nunca reportó. */
    public function segundosDesdeHeartbeat(): ?int
    {
        if ($this->ultimoHeartbeat === null) {
            return null;
        }

        return (new DateTimeImmutable())->getTimestamp() - $this->ultimoHeartbeat->getTimestamp();
    }

    public function getPantallas(): Collection { return $this->pantallas; }
    public function getTelemetrias(): Collection { return $this->telemetrias; }

    // ── Last Will MQTT (tarea 1.3) ──────────────────────────────────────────

    public function getLwtOfflineDesde(): ?DateTimeImmutable { return $this->lwtOfflineDesde; }

    /**
     * Llamado por MqttSubscribeCommand al recibir {"estado":"offline"} del
     * broker (el LWT real, disparado por el broker cuando el cliente se cae
     * de golpe).
     *
     * A propósito NO hay un "marcarLwtOffline forzando Desconectado" en
     * estadoCalculado() — ver el docblock de ese método. Un aviso de caída
     * es una señal razonable para acelerar la CONFIRMACIÓN de que algo volvió
     * (por eso {"estado":"online"} sí llama a registrarHeartbeat()), pero
     * acelerar la sospecha de que algo se cayó es al revés: un blip de red
     * (no una caída real) generaría bloqueos falsos, que es justo el bug que
     * motivó sacar el LWT de estadoCalculado(). Se sigue guardando el
     * timestamp (queda disponible vía getLwtOfflineDesde()) por si más
     * adelante se lo quiere mostrar como una señal aparte, del estilo
     * "posible problema de red, sin confirmar todavía" — no confundirla con
     * "Desconectado".
     */
    public function marcarLwtOffline(): static
    {
        $this->lwtOfflineDesde = new DateTimeImmutable();
        return $this;
    }

    /**
     * No la usa el flujo real de autenticación (ReproductorAuthService busca
     * por hash directo en el repositorio, ReproductorRepository::findByApiKeyHash()).
     * Se deja con hash_equals() en vez de === por si alguna vez se usa: una
     * comparación de string común es vulnerable a timing attack, aunque acá
     * el impacto práctico sea bajo por tratarse de un hash SHA-256 y no el
     * secreto en texto plano.
     */
    public function verificarApiKey(string $rawKey): bool
    {
        return hash_equals($this->apiKeyHash, hash('sha256', $rawKey));
    }

    /**
     * Guarda el hash ANTERIOR a una regeneración de clave, vigente por 48h.
     *
     * Llamado desde ReproductorCmsController justo antes de pisar apiKeyHash
     * con el nuevo valor. El margen de 48h cubre el caso real: alguien
     * regenera la clave, se olvida de copiarla a la Pi hasta el día
     * siguiente, y mientras tanto el equipo sigue autenticando con la vieja.
     */
    public function marcarHashAnterior(string $hashAnterior): static
    {
        $this->apiKeyHashAnterior = $hashAnterior;
        $this->apiKeyHashAnteriorVenceEn = new DateTimeImmutable('+48 hours');
        return $this;
    }

    // ── Credenciales MQTT ────────────────────────────────────────────────────

    /**
     * Usuario con el que este reproductor se conecta al broker.
     *
     * Los permisos son por equipo desde el 29/10/2026: cada reproductor tiene
     * su propio rol (MqttSecurityService::rolDe(), "spui-repro-17-rol") con su
     * id escrito en cada topic. No se usa el patrón %u de las ACL porque se
     * expande a este usuario ("spui-repro-17") y el topic lleva sólo el id
     * ("spui/telemetria/17"), así que nunca coincidiría.
     */
    public function mqttUsuario(): string
    {
        return self::mqttUsuarioDeId($this->id);
    }

    /**
     * Igual que mqttUsuario() pero sin necesitar la entidad, para cuando hay
     * que resolver el usuario a partir de un id suelto (por ejemplo al parsear
     * el topic de un mensaje entrante).
     */
    public static function mqttUsuarioDeId(int $id): string
    {
        return 'spui-repro-' . $id;
    }

    /**
     * Contraseña MQTT derivada de la API key.
     *
     * Deliberadamente NO es un secreto independiente. Si la Pi tuviera dos
     * credenciales distintas en su .env, se podrían desincronizar por separado
     * — que es exactamente lo que rompió la comunicación el 11/08: se regeneró
     * la API key desde el CMS y el .env quedó con la vieja, con el reproductor
     * devolviendo 401 en silencio durante días.
     *
     * Derivándola, el .env de la Pi sigue teniendo un solo secreto y regenerar
     * la API key regenera todo el vínculo de una sola vez.
     *
     * El salt (SPUI_MQTT_SALT) cumple dos funciones: que quien vea la base no
     * pueda derivar las contraseñas MQTT, y que esta contraseña no sea idéntica
     * al api_key_hash que ya está almacenado en la fila.
     *
     * OJO: cambiar el salt invalida las credenciales MQTT de TODOS los
     * reproductores y hay que recrear los clientes en el broker.
     *
     * @param string $rawKey La API key en claro. Sólo se conoce en el momento
     *                       de generarla o desde el cliente: el CMS guarda
     *                       únicamente su hash.
     */
    public static function mqttPassword(string $rawKey, string $salt): string
    {
        return hash('sha256', $rawKey . $salt);
    }

    public function __toString(): string { return $this->hostname; }
}
