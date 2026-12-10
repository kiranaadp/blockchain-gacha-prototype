# IoT ESP32 & MQTT Integration

## Arsitektur Topik MQTT (QoS 1)

Firmware ESP32 menggunakan library `256dpi/MQTT` (`<MQTT.h>`) dengan `MQTT_QOS = 1` dan `cleanSession = false`, sehingga publish telemetri (`telemetry/dispense`, `telemetry/heartbeat`), LWT, serta subscribe perintah (`cmd/dispense`, `cmd/reconcile`) berjalan penuh pada QoS 1 (`PUBACK` & session queuing).

| Arah | Topic | Payload Kunci |
| --- | --- | --- |
| Backend → ESP32 | `gacha/{machine_code}/cmd/dispense` | `{ dispense_id, pull_id, prize_id, machine_code, issued_at }` |
| Backend → ESP32 | `gacha/{machine_code}/cmd/reconcile` | `{ dispense_id, resolution, reconciled_at }` |
| ESP32 → Backend | `gacha/{machine_code}/telemetry/dispense` | `{ dispense_id, machine_code, status, sensor_result, uptime_ms }` |
| ESP32 → Backend | `gacha/{machine_code}/telemetry/heartbeat` | `{ machine_code, status, fsm_state, last_dispense_id, uptime_ms }` |

## Invariant Keamanan Perangkat (`DispenseStateMachine`)

1. **NVS Persistence**: Sebelum menggerakkan aktuator, ESP32 menyimpan `state = ACTUATING` dan `dispense_id` ke NVS (`Preferences`).
2. **Pemulihan Power/Network Loss**: Saat reboot, jika status di NVS adalah `ACTUATING`, firmware otomatis masuk status **`UNKNOWN`**, **tidak menggerakkan aktuator ulang**, mengirim telemetri `UNKNOWN`, dan menolak perintah baru hingga menerima `cmd/reconcile`.
3. **Deduplikasi QoS 1 Persisten (Bounded NVS History)**: Selain memeriksa `last_dispense_id` dan status `state != IDLE`, `DispenseStateMachine` menyimpan riwayat ring-buffer hingga **32 `dispense_id` terminal terakhir** di NVS (`history`), sehingga replay pesan `cmd/dispense` lama maupun duplikat QoS 1 setelah beberapa siklus transaksi tetap ditolak tanpa menggerakkan aktuator.

## Menjalankan Listener & Outbox Worker Laravel

```bash
cd backend
php artisan mqtt:listen
php artisan outbox:dispatch-mqtt
```

## Pengujian Real TCP MQTT Broker (QoS 1)

Untuk memverifikasi pertukaran paket MQTT QoS 1 nyata (`PUBLISH` / `PUBACK` + persistent session `clean = false`) antara `PhpMqttPublisher` Laravel dan simulasi perangkat ESP32 tanpa bergantung pada mock PHPUnit:

```bash
cd iot/mqtt-e2e
npm install
node qos1-broker-harness.mjs --self-test
```

Integrasi penuh bersama database & state machine Laravel juga dijalankan otomatis melalui `Esp32MqttIntegrationTest::test_real_tcp_mqtt_broker_qos1_roundtrip_settles_pull_without_mock` (`php vendor/bin/phpunit --testdox` di `backend/`).

## Build Firmware ESP32 & Dukungan TLS (`PlatformIO`)

1. Salin `iot/esp32_gacha/include/config.example.h` menjadi `iot/esp32_gacha/include/config.h` dan isi kredensial Wi-Fi + MQTT.
2. Untuk mengaktifkan **MQTTS (TLS)** di produksi, atur `#define MQTT_USE_TLS true`, `#define MQTT_PORT 8883`, dan isi `#define MQTT_CA_CERT` dengan Root CA PEM broker (`WiFiClientSecure::setCACert`).
3. Jalankan `pio run` di `iot/esp32_gacha/` (juga dijalankan otomatis di GitHub Actions CI workflow `.github/workflows/ci.yml`).
