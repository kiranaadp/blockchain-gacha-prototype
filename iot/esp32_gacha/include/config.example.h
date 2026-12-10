#pragma once

// Salin file ini menjadi include/config.h lalu isi kredensial lokal.
// JANGAN commit include/config.h ke repository.

#define WIFI_SSID "YOUR_WIFI_SSID"
#define WIFI_PASSWORD "YOUR_WIFI_PASSWORD"

#define MQTT_HOST "192.168.1.10"
#define MQTT_PORT 1883
#define MQTT_QOS 1
// Untuk MQTTS (TLS): ubah MQTT_USE_TLS menjadi true, MQTT_PORT menjadi 8883,
// dan isi MQTT_CA_CERT dengan Root CA PEM broker Anda.
#define MQTT_USE_TLS false
#define MQTT_TLS_INSECURE false
#define MQTT_CA_CERT ""
#define MQTT_USERNAME "gacha_esp32_001"
#define MQTT_PASSWORD "CHANGE_ME_MQTT_PASSWORD"

#define MACHINE_CODE "GACHA-001"
#define TOPIC_PREFIX "gacha"

// Hardware Pins (sesuaikan dengan wiring ESP32 & driver aktuator)
#define PIN_ACTUATOR 26
#define PIN_IR_SENSOR 27
#define IR_ACTIVE_LOW true

// Timing (milliseconds)
#define ACTUATE_TIMEOUT_MS 5000UL
#define IR_DEBOUNCE_MS 40UL
#define HEARTBEAT_INTERVAL_MS 15000UL
