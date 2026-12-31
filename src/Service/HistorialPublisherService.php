<?php

declare(strict_types=1);

namespace SPUI\Service;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Avisa al navegador que el Historial de un reproductor tiene eventos nuevos
 * (diciembre 2026), para que la página se actualice sola sin preguntar cada X
 * segundos. Mismo patrón "señal + pull" que ConexionPublisherService: el
 * mensaje no lleva datos, sólo hace que la página vuelva a pedir su zona.
 *
 * Topic propio (decisión de Mateo, 16/12/2026) y no el de conexión: los
 * eventos que llegan con la Pi conectada (apagó la pantalla, recibió una
 * alerta) no tienen por qué hacer que Pantallas, Contenidos, Playlists y
 * Programación vuelvan a pedir sus tablas. Sólo la página del Historial de
 * ese reproductor lo escucha. Sin retain y QoS 0; si el broker no está, se
 * anota en el log y sigue.
 */
final class HistorialPublisherService
{
    public const TOPIC_BASE = 'spui/cms/historial/';

    /** Para el permiso del usuario web (MqttSecurityService::asegurarClienteWeb). */
    public const TOPIC_PATRON = 'spui/cms/historial/#';

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly MqttConnectionFactory $mqttConnection,
        #[Autowire('%env(string:MQTT_HOST)%')]
        private readonly string $mqttHost,
        #[Autowire('%env(int:MQTT_PORT)%')]
        private readonly int $mqttPort,
        #[Autowire('%env(string:MQTT_USER)%')]
        private readonly string $mqttUser,
        #[Autowire('%env(string:MQTT_PASS)%')]
        private readonly string $mqttPass,
    ) {
    }

    /**
     * Después de grabar: la página que reciba esto vuelve a pedir la zona y
     * tiene que encontrar los eventos ya guardados.
     *
     * @param list<int> $reproductorIds
     */
    public function avisar(array $reproductorIds): void
    {
        $reproductorIds = array_values(array_unique($reproductorIds));
        if ($reproductorIds === []) {
            return;
        }

        try {
            $client = new MqttClient($this->mqttHost, $this->mqttPort, 'spui-cms-historial-' . bin2hex(random_bytes(4)));
            $client->connect($this->conexion(), useCleanSession: true);
            foreach ($reproductorIds as $id) {
                $client->publish(self::TOPIC_BASE . $id, '{}', MqttClient::QOS_AT_MOST_ONCE, false);
            }
            $client->disconnect();
        } catch (\Throwable $e) {
            // Sin el aviso sólo se pierde que la página se actualice sola: el
            // evento ya está guardado y aparece al recargar.
            $this->logger->warning('MQTT aviso de historial falló (¿Mosquitto corriendo en {host}:{port}?): {msg}', [
                'host' => $this->mqttHost,
                'port' => $this->mqttPort,
                'msg'  => $e->getMessage(),
                'ids'  => $reproductorIds,
            ]);
        }
    }

    private function conexion(): ConnectionSettings
    {
        return $this->mqttConnection
            ->paraCredenciales($this->mqttUser, $this->mqttPass)
            ->setConnectTimeout(3)
            ->setSocketTimeout(3);
    }
}
