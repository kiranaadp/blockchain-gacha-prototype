<?php

namespace App\Console\Commands;

use App\Models\Machine;
use App\Services\DispenseService;
use Illuminate\Console\Command;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;
use Throwable;

class MqttListenCommand extends Command
{
    protected $signature = 'mqtt:listen';

    protected $description = 'Subscribe to ESP32 MQTT telemetry (QoS 1) and update dispense/machine state';

    public function handle(DispenseService $dispenseService): int
    {
        $host = (string) config('services.mqtt.host', '127.0.0.1');
        $port = (int) config('services.mqtt.port', 1883);
        $prefix = trim((string) config('services.mqtt.topic_prefix', 'gacha'), '/');
        $clientId = sprintf('%s-sub-%s', (string) config('services.mqtt.client_id', 'gacha-backend'), bin2hex(random_bytes(4)));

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
        $this->info("Connecting to MQTT broker {$host}:{$port} (prefix={$prefix})...");
        $client->connect($settings, true);

        $dispenseTopic = "{$prefix}/+/telemetry/dispense";
        $heartbeatTopic = "{$prefix}/+/telemetry/heartbeat";

        $client->subscribe($dispenseTopic, function (string $topic, string $message) use ($dispenseService, $prefix): void {
            $parts = explode('/', $topic);
            $machineCode = $parts[1] ?? '';
            if ($machineCode === '' || ! str_starts_with($topic, "{$prefix}/")) {
                return;
            }

            try {
                $payload = json_decode($message, true, flags: JSON_THROW_ON_ERROR);
                $dispenseId = (string) ($payload['dispense_id'] ?? '');
                if ($dispenseId === '') {
                    $this->warn("Ignored telemetry on {$topic}: missing dispense_id.");

                    return;
                }

                $job = $dispenseService->handleTelemetry($machineCode, $dispenseId, $payload);
                $this->info("[{$machineCode}] dispense={$job->dispense_id} status={$job->status}");
            } catch (Throwable $e) {
                $this->error("Telemetry processing failed ({$topic}): {$e->getMessage()}");
            }
        }, (int) config('services.mqtt.qos', 1));

        $client->subscribe($heartbeatTopic, function (string $topic, string $message): void {
            $parts = explode('/', $topic);
            $machineCode = $parts[1] ?? '';
            if ($machineCode !== '') {
                Machine::query()
                    ->where('machine_code', $machineCode)
                    ->update(['last_seen_at' => now()]);
            }
        }, 1);

        $this->info("Listening on {$dispenseTopic} and {$heartbeatTopic}...");
        $client->loop(true);

        return self::SUCCESS;
    }
}
