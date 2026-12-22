<?php

declare(strict_types=1);

namespace SPUI\Service;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * La señal de que los avisos cambiaron (diciembre 2026, etapa 4): la campana
 * de cada pestaña la escucha (core/campana.js) y vuelve a pedir su contador.
 *
 * Mismo patrón que ConexionPublisherService, «señal MQTT + pedido HTTP»: no
 * viaja ningún dato, sólo un número de versión, porque las credenciales del
 * usuario web del broker van en el HTML de todos (MqttSecurityService::
 * paraNavegador). QoS 0 y sin retain: una pestaña que se abre después ya
 * trae el contador en su HTML.
 */
final class AvisoPublisherService
{
    public const TOPIC = 'spui/cms/avisos';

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

    public function avisar(int $version): void
    {
        try {
            $client = new MqttClient($this->mqttHost, $this->mqttPort, 'spui-cms-avisos-' . bin2hex(random_bytes(4)));
            $client->connect($this->conexion(), useCleanSession: true);
            $client->publish(self::TOPIC, json_encode(['v' => $version]), MqttClient::QOS_AT_MOST_ONCE, false);
            $client->disconnect();
        } catch (\Throwable $e) {
            // Sin la señal, lo único que se pierde es que la campana se
            // actualice sola: el aviso ya está guardado y aparece al recargar.
            $this->logger->warning('MQTT señal de avisos falló (¿Mosquitto corriendo en {host}:{port}?): {msg}', [
                'host' => $this->mqttHost,
                'port' => $this->mqttPort,
                'msg'  => $e->getMessage(),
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
