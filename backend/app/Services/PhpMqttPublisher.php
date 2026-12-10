<?php

namespace App\Services;

use App\Contracts\MqttPublisher;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;

class PhpMqttPublisher implements MqttPublisher
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function publish(string $topic, array $payload, int $qos = 1): void
    {
        $host = (string) config('services.mqtt.host', '127.0.0.1');
        $port = (int) config('services.mqtt.port', 1883);
        $clientId = sprintf('%s-pub-%s', (string) config('services.mqtt.client_id', 'gacha-backend'), bin2hex(random_bytes(4)));

        $settings = (new ConnectionSettings())
            ->setUseTls((bool) config('services.mqtt.tls', false))
            ->setKeepAliveInterval(30);

        $username = (string) config('services.mqtt.username', '');
        $password = (string) config('services.mqtt.password', '');
        if ($username !== '') {
            $settings = $settings
                ->setUsername($username)
                ->setPassword($password !== '' ? $password : null);
        }

        $client = new MqttClient($host, $port, $clientId, MqttClient::MQTT_3_1_1);
        $client->connect($settings, true);

        try {
            $client->publish(
                $topic,
                json_encode($payload, JSON_THROW_ON_ERROR),
                $qos,
                false,
            );
            $client->loop(true, true, 1);
        } finally {
            $client->disconnect();
        }
    }
}
