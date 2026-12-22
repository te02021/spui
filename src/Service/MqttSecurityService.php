<?php

declare(strict_types=1);

namespace SPUI\Service;

use PhpMqtt\Client\MqttClient;
use Psr\Log\LoggerInterface;
use SPUI\Entity\Reproductor;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Alta y baja de credenciales MQTT de los reproductores en el broker.
 *
 * Mosquitto 2.x expone el plugin Dynamic Security, que administra usuarios y
 * permisos publicando en el topic $CONTROL/dynamic-security/v1 en vez de
 * escribir archivos de texto. Eso es lo que permite que el CMS dé de alta un
 * reproductor sin tocar el disco del broker ni reiniciarlo.
 *
 * La alternativa (password_file + acl_file) exigiría que PHP ejecutara
 * mosquitto_passwd.exe dentro del directorio de instalación y reiniciara el
 * servicio de Windows. Ese directorio requiere permisos de administrador —
 * verificado en el entorno de desarrollo, donde una shell normal no puede ni
 * escribir un backup ahí — así que en la VM fallaría.
 *
 * Todas las operaciones degradan a un warning en el log: que el broker esté
 * caído no puede impedir dar de alta un reproductor en el CMS. La credencial
 * se sincroniza después con sincronizar().
 */
final class MqttSecurityService
{
    /** Topic de control del plugin. Sólo el usuario admin puede publicar acá. */
    private const TOPIC_CONTROL = '$CONTROL/dynamic-security/v1';

    /**
     * Rol que agrupa los permisos de un reproductor.
     *
     * Se crea en la tarea 1.0.b; hasta entonces los clientes se crean sin rol
     * y el broker les aplica el default. Asignarlo ahora es inocuo: si el rol
     * todavía no existe, el broker responde con error y se loguea, sin romper
     * el alta.
     */
    public const ROL_REPRODUCTOR = 'spui-reproductor';

    /** Rol del propio CMS (creado a mano — ver config/mosquitto/README.md). */
    public const ROL_CMS = 'spui-cms-rol';

    /**
     * Usuario y rol del navegador: el panel del CMS suscrito a spui/qr/# para
     * ver los escaneos en vivo, y a spui/cms/conexion/# para destrabar los
     * botones de los listados cuando un reproductor vuelve, y a
     * spui/telemetria/vivo/# para la telemetría en vivo. Es el único cliente
     * MQTT cuyas credenciales viajan al navegador, así que su rol es de SÓLO
     * LECTURA y sólo sobre esos tres topics — quien las tome de la página no
     * puede publicar nada ni leer alertas, comandos ni la telemetría que se
     * guarda (spui/telemetria/{id}).
     */
    public const USUARIO_WEB = 'spui-cms-web';
    public const ROL_WEB     = 'spui-cms-web';

    /** Telemetría en vivo: la Pi publica en spui/telemetria/vivo/{id} (ver pi-client/spui/telemetria.py). */
    public const TOPIC_TELEMETRIA_VIVO = 'spui/telemetria/vivo/';

    /**
     * Puerto del listener WebSocket del broker (ver config/mosquitto/
     * mosquitto.conf). Constante y no variable de entorno a propósito: es un
     * detalle del broker que el CMS ya conoce por el archivo de config que
     * versiona él mismo, y sumar otra variable sería configurar dos veces lo
     * mismo con riesgo de que queden distintas.
     */
    public const PUERTO_WEBSOCKET = 9001;

    /**
     * Ruta por la que Apache reexpone el listener WebSocket cuando el CMS se
     * sirve por HTTPS (ver config/mosquitto/README.md, sección de producción).
     *
     * Lleva el nombre de la app porque el vhost es compartido con el resto de
     * la intranet: la ruta cuelga del prefijo de esta instalación, no de la
     * raíz del dominio.
     */
    public const RUTA_WEBSOCKET = '/spui-mqtt';

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly MqttConnectionFactory $mqttConnection,
        private readonly CacheInterface $cache,
        #[Autowire('%env(string:MQTT_HOST)%')]
        private readonly string $mqttHost,
        #[Autowire('%env(int:MQTT_PORT)%')]
        private readonly int $mqttPort,
        #[Autowire('%env(string:MQTT_ADMIN_USER)%')]
        private readonly string $adminUser,
        #[Autowire('%env(string:MQTT_ADMIN_PASS)%')]
        private readonly string $adminPass,
        #[Autowire('%env(string:SPUI_MQTT_SALT)%')]
        private readonly string $salt,
    ) {}

    /**
     * Da de alta (o actualiza) la credencial MQTT de un reproductor.
     *
     * Se llama al crear el reproductor y al regenerar su API key, porque la
     * contraseña MQTT se deriva de ella: si cambia la API key y no se
     * sincroniza acá, el equipo autentica bien por HTTP pero el broker lo
     * rechaza, y las alertas dejan de llegar sin ningún error visible.
     *
     * Es idempotente: si el cliente ya existe se le actualiza la contraseña en
     * lugar de fallar.
     *
     * @param string $rawKey La API key en claro (sólo disponible al generarla).
     * @return bool true si el broker confirmó la operación.
     */
    public function sincronizar(Reproductor $reproductor, string $rawKey): bool
    {
        $usuario  = $reproductor->mqttUsuario();
        $password = Reproductor::mqttPassword($rawKey, $this->salt);

        // createClient falla si ya existe, así que se intenta primero el alta y
        // se cae a actualizar la contraseña. El orden importa: es el camino que
        // funciona tanto para un reproductor nuevo como para uno al que se le
        // regeneró la clave.
        $comandos = array_merge([
            [
                'command'  => 'createClient',
                'username' => $usuario,
                'password' => $password,
            ],
            [
                'command'  => 'setClientPassword',
                'username' => $usuario,
                'password' => $password,
            ],
        ], $this->comandosPermisos($reproductor));

        $ok = $this->enviar($comandos, 'alta/actualización', $usuario);
        if ($ok) {
            $this->cache->delete($this->clavePermisos($reproductor));
        }
        return $ok;
    }

    /**
     * Nombre del rol propio de un reproductor (permisos por equipo, 29/10/2026).
     *
     * Antes todos compartían ROL_REPRODUCTOR, con permisos sobre spui/telemetria/#,
     * spui/estado/# y spui/comandos/#: cualquier equipo podía publicar
     * telemetría o estado a nombre de otro y leer los comandos de otro. Las ACL
     * de Dynamic Security no pueden decir "su propio id" (%u se expande al
     * usuario, spui-repro-17, y el topic lleva sólo 17), así que cada equipo
     * tiene un rol con su id escrito en cada topic.
     */
    public static function rolDe(Reproductor $reproductor): string
    {
        return 'spui-repro-' . $reproductor->getId() . '-rol';
    }

    /**
     * Lo que puede hacer un reproductor, y nada más: publicar su telemetría
     * (normal y en vivo) y su estado (incluido el aviso de caída que el broker
     * publica en su nombre, LWT); suscribirse a la alerta global y a sus
     * propias alertas y comandos.
     *
     * El rol genérico se quita al FINAL, después de asignar el nuevo: el
     * plugin procesa los comandos en orden, y así el equipo no queda ni un
     * instante sin permisos aunque esté conectado.
     *
     * @return list<array<string, mixed>>
     */
    private function comandosPermisos(Reproductor $reproductor): array
    {
        $id   = $reproductor->getId();
        $rol  = self::rolDe($reproductor);
        $acl  = static fn(string $tipo, string $topic) => [
            'command' => 'addRoleACL', 'rolename' => $rol, 'acltype' => $tipo,
            'topic' => $topic, 'priority' => -1, 'allow' => true,
        ];
        $lee = ['spui/alertas/emergencia', 'spui/alertas/reproductor/' . $id, 'spui/comandos/reproductor/' . $id];

        $comandos = [['command' => 'createRole', 'rolename' => $rol]];
        foreach (['spui/telemetria/' . $id, self::TOPIC_TELEMETRIA_VIVO . $id, 'spui/estado/reproductor/' . $id] as $topic) {
            $comandos[] = $acl('publishClientSend', $topic);
        }
        foreach ($lee as $topic) {
            $comandos[] = $acl('subscribeLiteral', $topic);
            $comandos[] = $acl('publishClientReceive', $topic);
        }
        $comandos[] = ['command' => 'addClientRole', 'username' => $reproductor->mqttUsuario(), 'rolename' => $rol];
        $comandos[] = ['command' => 'removeClientRole', 'username' => $reproductor->mqttUsuario(), 'rolename' => self::ROL_REPRODUCTOR];

        return $comandos;
    }

    private function clavePermisos(Reproductor $reproductor): string
    {
        // Con versión: si cambian los permisos, subirla rehace el rol de todos
        // en su próximo sync en vez de esperar a que venza la hora.
        return 'spui.mqtt.permisos_repro.v1.' . $reproductor->getId();
    }

    /**
     * Se asegura de que el reproductor tenga su rol propio. Lo llama cada sync
     * (SyncController), cacheado una hora: así los equipos que ya existían
     * pasan solos a los permisos por equipo, y un broker reinstalado los
     * recupera sin pasos manuales. No toca la contraseña (no se la conoce:
     * se guarda sólo el hash de la API key).
     */
    public function asegurarPermisos(Reproductor $reproductor): bool
    {
        return $this->cache->get($this->clavePermisos($reproductor), function (ItemInterface $item) use ($reproductor): bool {
            $ok = $this->enviar($this->comandosPermisos($reproductor), 'permisos por equipo', $reproductor->mqttUsuario());
            // Broker caído: reintentar en el próximo minuto, no en una hora.
            $item->expiresAfter($ok ? 3600 : 60);
            return $ok;
        });
    }

    /**
     * Revoca la credencial MQTT de un reproductor.
     *
     * Se llama al eliminar el reproductor del CMS. Si no se hiciera, la
     * credencial quedaría válida en el broker indefinidamente y un equipo dado
     * de baja podría seguir conectándose.
     */
    public function revocar(Reproductor $reproductor): bool
    {
        $this->cache->delete($this->clavePermisos($reproductor));
        return $this->enviar(
            [
                ['command' => 'deleteClient', 'username' => $reproductor->mqttUsuario()],
                ['command' => 'deleteRole', 'rolename' => self::rolDe($reproductor)],
            ],
            'revocación',
            $reproductor->mqttUsuario(),
        );
    }

    /**
     * Deshabilita la credencial sin borrarla.
     *
     * Útil para sacar de circulación un equipo sospechoso conservando su
     * configuración: enableClient lo revierte sin tener que regenerar la clave.
     */
    public function deshabilitar(Reproductor $reproductor): bool
    {
        return $this->enviar(
            [['command' => 'disableClient', 'username' => $reproductor->mqttUsuario()]],
            'deshabilitación',
            $reproductor->mqttUsuario(),
        );
    }

    // ── Cliente del navegador (contador de escaneos en vivo) ─────────────────

    /**
     * Contraseña del usuario web, derivada del salt que ya existe.
     *
     * Mismo criterio que la del reproductor (Reproductor::mqttPassword): no es
     * un secreto independiente. Así no hay que sumar otra variable de entorno
     * ni un paso manual de instalación — el CMS deriva la contraseña, da de
     * alta el cliente en el broker y se la pasa al navegador, todo solo.
     *
     * Que sea derivable con el salt no la debilita en la práctica: esta
     * contraseña VIAJA AL NAVEGADOR y se lee en el HTML de la página. Lo que
     * la vuelve inofensiva no es que sea secreta, es su ACL de sólo lectura
     * sobre spui/qr/#.
     */
    public function passwordWeb(): string
    {
        return hash('sha256', self::USUARIO_WEB . $this->salt);
    }

    /**
     * URL del broker tal como la tiene que ver el navegador.
     *
     * Se usa el host por el que el navegador llegó al CMS, NO MQTT_HOST. Es el
     * mismo criterio que QrGeneratorService::urlRedirect(): el que abre el
     * panel puede estar en cualquier máquina, y lo único que sabemos con
     * certeza que él alcanza es la dirección por la que acaba de entrar.
     *
     * MQTT_HOST no sirve acá aunque parezca el dato correcto: hoy vale
     * 'spui-broker.unraf.local', un nombre que existe en el archivo hosts de
     * la máquina del CMS (apuntando a 127.0.0.1) y que ninguna otra computadora
     * resuelve. Pasárselo al navegador de un operador remoto lo dejaría
     * intentando conectarse a un host inexistente, sin ningún error visible más
     * que un contador que no se mueve.
     *
     * Esto vale porque el broker corre en la misma máquina que el CMS, en
     * desarrollo y en la VM. Si algún día se separan, este método es el único
     * lugar a cambiar.
     *
     * Hay dos formas de la URL según cómo se sirva el CMS, y no es una
     * preferencia: un navegador BLOQUEA ws:// dentro de una página https://
     * por contenido mixto, en silencio, dejando sólo un contador que no se
     * mueve.
     *
     * - CMS por http (desarrollo): ws:// directo al puerto 9001 del broker.
     * - CMS por https (producción): wss:// por el puerto del propio sitio,
     *   contra la ruta que Apache reexpone con mod_proxy_wstunnel hacia
     *   ws://127.0.0.1:9001. Así viaja con el certificado del sitio, sin abrir
     *   ningún puerto más ni emitir un certificado propio para el broker —
     *   que además, siendo autofirmado, cada operador tendría que confiar a
     *   mano en su navegador.
     *
     * Se usa getBasePath() y no la raíz del dominio porque en producción esta
     * app cuelga de un prefijo dentro de la intranet, compartiendo vhost con
     * las demás. getBasePath() ya trae ese prefijo sin el front controller, y
     * en desarrollo (DocumentRoot apuntando a public/) vale ''.
     */
    public function urlWebsocket(Request $request): string
    {
        if ($request->isSecure()) {
            return 'wss://' . $request->getHttpHost() . $request->getBasePath() . self::RUTA_WEBSOCKET;
        }

        return 'ws://' . $request->getHost() . ':' . self::PUERTO_WEBSOCKET;
    }

    /**
     * Da de alta el rol y el cliente del navegador, una sola vez.
     *
     * Se llama al abrir el modal de un contenido QR, no en la instalación: el
     * pedido era que no hubiera ningún paso manual de configuración. El
     * resultado se cachea para no abrir una conexión al broker en cada
     * apertura del modal, pero con TTL — si el broker se reinstala (ya pasó
     * dos veces, ver el encabezado de mosquitto.conf), el alta se rehace sola
     * dentro de la hora en vez de quedar rota para siempre.
     *
     * También le agrega al rol del CMS el permiso de publicar en spui/qr/#:
     * sin eso el broker acepta la conexión del publicador y descarta el
     * mensaje del escaneo en silencio, que es de los fallos más difíciles de
     * ver acá.
     */
    public function asegurarClienteWeb(): bool
    {
        // La clave lleva versión: al sumar permisos (v2: avisos de conexión;
        // v3: telemetría en vivo; v4: avisos del Historial; v5: la campana,
        // spui/cms/avisos, diciembre 2026), cambiarla fuerza a rehacer el alta en el
        // próximo pedido en vez de esperar a que venza la que quedó cacheada
        // con los permisos viejos.
        return $this->cache->get('spui.mqtt.cliente_web.v5', function (ItemInterface $item): bool {
            $comandos = [
                ['command' => 'createRole', 'rolename' => self::ROL_WEB],
                [
                    'command'  => 'addRoleACL',
                    'rolename' => self::ROL_WEB,
                    'acltype'  => 'subscribePattern',
                    'topic'    => 'spui/qr/#',
                    'priority' => -1,
                    'allow'    => true,
                ],
                // Suscribirse no alcanza: sin publishClientReceive el broker
                // acepta la suscripción y después no le entrega ningún mensaje.
                [
                    'command'  => 'addRoleACL',
                    'rolename' => self::ROL_WEB,
                    'acltype'  => 'publishClientReceive',
                    'topic'    => 'spui/qr/#',
                    'priority' => -1,
                    'allow'    => true,
                ],
                [
                    'command'  => 'createClient',
                    'username' => self::USUARIO_WEB,
                    'password' => $this->passwordWeb(),
                ],
                [
                    'command'  => 'setClientPassword',
                    'username' => self::USUARIO_WEB,
                    'password' => $this->passwordWeb(),
                ],
                [
                    'command'  => 'addClientRole',
                    'username' => self::USUARIO_WEB,
                    'rolename' => self::ROL_WEB,
                ],
                // El permiso que le falta al publicador del propio CMS.
                [
                    'command'  => 'addRoleACL',
                    'rolename' => self::ROL_CMS,
                    'acltype'  => 'publishClientSend',
                    'topic'    => 'spui/qr/#',
                    'priority' => -1,
                    'allow'    => true,
                ],
                // Avisos de conexión de reproductores (ConexionPublisherService):
                // el navegador los lee para destrabar/trabar los botones de los
                // listados sin recargar. Siguen siendo de sólo lectura, y el
                // mensaje no dice nada que no muestre ya la tabla.
                [
                    'command'  => 'addRoleACL',
                    'rolename' => self::ROL_WEB,
                    'acltype'  => 'subscribePattern',
                    'topic'    => ConexionPublisherService::TOPIC_PATRON,
                    'priority' => -1,
                    'allow'    => true,
                ],
                [
                    'command'  => 'addRoleACL',
                    'rolename' => self::ROL_WEB,
                    'acltype'  => 'publishClientReceive',
                    'topic'    => ConexionPublisherService::TOPIC_PATRON,
                    'priority' => -1,
                    'allow'    => true,
                ],
                [
                    'command'  => 'addRoleACL',
                    'rolename' => self::ROL_CMS,
                    'acltype'  => 'publishClientSend',
                    'topic'    => ConexionPublisherService::TOPIC_PATRON,
                    'priority' => -1,
                    'allow'    => true,
                ],
                // Telemetría en vivo (la publica la propia Pi, cada 1 s, sólo
                // mientras alguien mira la pantalla de telemetría): temperatura
                // y RAM, lo mismo que ya muestra esa pantalla.
                [
                    'command'  => 'addRoleACL',
                    'rolename' => self::ROL_WEB,
                    'acltype'  => 'subscribePattern',
                    'topic'    => self::TOPIC_TELEMETRIA_VIVO . '#',
                    'priority' => -1,
                    'allow'    => true,
                ],
                [
                    'command'  => 'addRoleACL',
                    'rolename' => self::ROL_WEB,
                    'acltype'  => 'publishClientReceive',
                    'topic'    => self::TOPIC_TELEMETRIA_VIVO . '#',
                    'priority' => -1,
                    'allow'    => true,
                ],
                // Avisos del Historial de un reproductor (HistorialPublisherService,
                // diciembre 2026): sin datos, sólo hacen que la página vuelva a
                // pedir su zona. Lectura para el navegador, envío para el CMS.
                [
                    'command'  => 'addRoleACL',
                    'rolename' => self::ROL_WEB,
                    'acltype'  => 'subscribePattern',
                    'topic'    => HistorialPublisherService::TOPIC_PATRON,
                    'priority' => -1,
                    'allow'    => true,
                ],
                [
                    'command'  => 'addRoleACL',
                    'rolename' => self::ROL_WEB,
                    'acltype'  => 'publishClientReceive',
                    'topic'    => HistorialPublisherService::TOPIC_PATRON,
                    'priority' => -1,
                    'allow'    => true,
                ],
                [
                    'command'  => 'addRoleACL',
                    'rolename' => self::ROL_CMS,
                    'acltype'  => 'publishClientSend',
                    'topic'    => HistorialPublisherService::TOPIC_PATRON,
                    'priority' => -1,
                    'allow'    => true,
                ],
                // La señal de la campana (AvisoPublisherService, diciembre
                // 2026): sólo un número de versión, para que cada pestaña
                // vuelva a pedir su contador.
                [
                    'command'  => 'addRoleACL',
                    'rolename' => self::ROL_WEB,
                    'acltype'  => 'subscribePattern',
                    'topic'    => AvisoPublisherService::TOPIC,
                    'priority' => -1,
                    'allow'    => true,
                ],
                [
                    'command'  => 'addRoleACL',
                    'rolename' => self::ROL_WEB,
                    'acltype'  => 'publishClientReceive',
                    'topic'    => AvisoPublisherService::TOPIC,
                    'priority' => -1,
                    'allow'    => true,
                ],
                [
                    'command'  => 'addRoleACL',
                    'rolename' => self::ROL_CMS,
                    'acltype'  => 'publishClientSend',
                    'topic'    => AvisoPublisherService::TOPIC,
                    'priority' => -1,
                    'allow'    => true,
                ],
            ];

            $ok = $this->enviar($comandos, 'alta del cliente web', self::USUARIO_WEB);

            // Broker caído: reintentar enseguida, no dejar el contador muerto
            // una hora entera por una caída de un minuto.
            $item->expiresAfter($ok ? 3600 : 60);

            return $ok;
        });
    }

    /**
     * Todo lo que necesita el navegador para suscribirse a un topic.
     *
     * Un solo lugar para armarlo, lo use quien lo use (el contador de
     * escaneos de un QR, los avisos de conexión de los listados). Devuelve
     * null si no se pudo dar de alta el cliente web: mejor una página que no
     * se actualiza sola que un navegador reintentando contra un broker que no
     * lo va a dejar entrar.
     *
     * @return array{url:string,usuario:string,password:string,topic:string}|null
     */
    public function paraNavegador(Request $request, string $topic): ?array
    {
        if (!$this->asegurarClienteWeb()) {
            return null;
        }

        return [
            'url'      => $this->urlWebsocket($request),
            'usuario'  => self::USUARIO_WEB,
            'password' => $this->passwordWeb(),
            'topic'    => $topic,
        ];
    }

    // -------------------------------------------------------------------------

    /**
     * Publica una tanda de comandos en el topic de control.
     *
     * El plugin acepta varios comandos en un solo mensaje y los procesa en
     * orden, así que alta + contraseña + rol viajan juntos.
     *
     * Se publica con QoS 1: a diferencia de una alerta, que si se pierde se
     * vuelve a intentar en el próximo sync, perder un comando de alta dejaría
     * al reproductor sin poder conectarse nunca y sin ninguna señal de por qué.
     *
     * @param list<array<string,mixed>> $comandos
     */
    private function enviar(array $comandos, string $operacion, string $usuario): bool
    {
        try {
            $client = new MqttClient(
                $this->mqttHost,
                $this->mqttPort,
                // El client_id lleva un sufijo aleatorio porque MQTT desconecta
                // al cliente anterior cuando se conecta otro con el mismo id.
                // Dos altas simultáneas desde el CMS se cortarían entre sí.
                'spui-cms-dynsec-' . bin2hex(random_bytes(4)),
            );

            $client->connect($this->conexionAdmin(), useCleanSession: true);
            $client->publish(
                self::TOPIC_CONTROL,
                json_encode(['commands' => $comandos], JSON_THROW_ON_ERROR),
                MqttClient::QOS_AT_LEAST_ONCE,
            );
            $client->disconnect();

            $this->logger->info('MQTT credencial: {op} de {usuario} enviada al broker.', [
                'op'      => $operacion,
                'usuario' => $usuario,
            ]);

            return true;
        } catch (\Throwable $e) {
            // Nunca romper la operación del CMS por esto. El reproductor queda
            // dado de alta y funcionando por HTTP; lo único que falta es su
            // credencial MQTT, que se resincroniza volviendo a guardar.
            $this->logger->warning(
                'MQTT credencial: falló la {op} de {usuario} (¿broker en {host}:{port}?): {msg}',
                [
                    'op'      => $operacion,
                    'usuario' => $usuario,
                    'host'    => $this->mqttHost,
                    'port'    => $this->mqttPort,
                    'msg'     => $e->getMessage(),
                ],
            );

            return false;
        }
    }

    private function conexionAdmin(): \PhpMqtt\Client\ConnectionSettings
    {
        return $this->mqttConnection
            ->paraCredenciales($this->adminUser, $this->adminPass)
            ->setConnectTimeout(3)
            ->setSocketTimeout(3);
    }
}
