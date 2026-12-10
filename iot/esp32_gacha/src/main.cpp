#include <Arduino.h>
#include <ArduinoJson.h>
#include <MQTT.h>
#include <Preferences.h>
#include <WiFi.h>
#if __has_include("config.h")
#include "config.h"
#else
#include "config.example.h"
#endif

#ifndef MQTT_QOS
#define MQTT_QOS 1
#endif

#ifndef MQTT_USE_TLS
#define MQTT_USE_TLS false
#endif

#ifndef MQTT_TLS_INSECURE
#define MQTT_TLS_INSECURE false
#endif

#if MQTT_USE_TLS
#include <WiFiClientSecure.h>
#endif

#include "DispenseStateMachine.h"

using gacha::CommandDecision;
using gacha::DispenseState;
using gacha::DispenseStateMachine;
using gacha::IStateStorage;
using gacha::stateToString;

class NvsStateStorage : public IStateStorage {
public:
    void begin() { prefs_.begin("gacha_nvs", false); }

    DispenseState loadState() override {
        uint8_t raw = prefs_.getUChar("state", static_cast<uint8_t>(DispenseState::IDLE));
        if (raw > static_cast<uint8_t>(DispenseState::UNKNOWN)) {
            return DispenseState::UNKNOWN;
        }
        return static_cast<DispenseState>(raw);
    }

    std::string loadLastDispenseId() override {
        String val = prefs_.getString("dispense_id", "");
        return std::string(val.c_str());
    }

    void saveState(DispenseState state, const std::string& dispenseId) override {
        prefs_.putUChar("state", static_cast<uint8_t>(state));
        prefs_.putString("dispense_id", dispenseId.c_str());
    }

    std::vector<std::string> loadProcessedHistory() override {
        String raw = prefs_.getString("history", "");
        std::vector<std::string> result;
        int start = 0;
        while (start < static_cast<int>(raw.length())) {
            int sep = raw.indexOf('\n', start);
            String token = (sep == -1) ? raw.substring(start) : raw.substring(start, sep);
            token.trim();
            if (token.length() > 0) {
                result.emplace_back(token.c_str());
            }
            if (sep == -1) {
                break;
            }
            start = sep + 1;
        }
        return result;
    }

    void saveProcessedHistory(const std::vector<std::string>& history) override {
        String joined;
        for (std::size_t i = 0; i < history.size(); ++i) {
            if (i > 0) {
                joined += '\n';
            }
            joined += history[i].c_str();
        }
        prefs_.putString("history", joined);
    }

private:
    Preferences prefs_;
};

#if MQTT_USE_TLS
WiFiClientSecure wifiClient;
#else
WiFiClient wifiClient;
#endif
// 256dpi/MQTT supports QoS 1 on publish(), subscribe(), and setWill() (PUBACK delivery).
MQTTClient mqttClient(1024);
NvsStateStorage nvsStorage;
DispenseStateMachine stateMachine(nvsStorage);

String cmdDispenseTopic = String(TOPIC_PREFIX) + "/" + MACHINE_CODE + "/cmd/dispense";
String cmdReconcileTopic = String(TOPIC_PREFIX) + "/" + MACHINE_CODE + "/cmd/reconcile";
String telemetryDispenseTopic = String(TOPIC_PREFIX) + "/" + MACHINE_CODE + "/telemetry/dispense";
String telemetryHeartbeatTopic = String(TOPIC_PREFIX) + "/" + MACHINE_CODE + "/telemetry/heartbeat";

unsigned long lastHeartbeatAt = 0;
bool pendingUnknownPublish = false;

bool readIrDetected() {
    int raw = digitalRead(PIN_IR_SENSOR);
    return IR_ACTIVE_LOW ? (raw == LOW) : (raw == HIGH);
}

bool publishDispenseTelemetry(const char* dispenseId, const char* status, const char* sensorResult) {
    JsonDocument doc;
    doc["dispense_id"] = dispenseId;
    doc["machine_code"] = MACHINE_CODE;
    doc["status"] = status;
    doc["sensor_result"] = sensorResult;
    doc["uptime_ms"] = millis();

    String out;
    serializeJson(doc, out);
    return mqttClient.publish(telemetryDispenseTopic, out, false, MQTT_QOS);
}

bool publishHeartbeat(const char* status) {
    JsonDocument doc;
    doc["machine_code"] = MACHINE_CODE;
    doc["status"] = status;
    doc["fsm_state"] = stateToString(stateMachine.state());
    doc["last_dispense_id"] = stateMachine.lastDispenseId().c_str();
    doc["uptime_ms"] = millis();

    String out;
    serializeJson(doc, out);
    return mqttClient.publish(telemetryHeartbeatTopic, out, false, MQTT_QOS);
}

bool runActuatorAndAwaitIr() {
    digitalWrite(PIN_ACTUATOR, HIGH);
    unsigned long startMs = millis();
    unsigned long activeSinceMs = 0;
    bool detected = false;

    while (millis() - startMs < ACTUATE_TIMEOUT_MS) {
        if (readIrDetected()) {
            if (activeSinceMs == 0) {
                activeSinceMs = millis();
            } else if (millis() - activeSinceMs >= IR_DEBOUNCE_MS) {
                detected = true;
                break;
            }
        } else {
            activeSinceMs = 0;
        }
        delay(5);
    }

    digitalWrite(PIN_ACTUATOR, LOW);
    return detected;
}

void onMqttMessage(String& topic, String& payload) {
    JsonDocument doc;
    DeserializationError err = deserializeJson(doc, payload);
    if (err) {
        return;
    }

    const char* dispenseIdRaw = doc["dispense_id"] | "";
    std::string dispenseId(dispenseIdRaw);

    if (topic == cmdReconcileTopic) {
        if (stateMachine.reconcile(dispenseId)) {
            publishHeartbeat("online_reconciled");
        }
        return;
    }

    if (topic == cmdDispenseTopic) {
        CommandDecision decision = stateMachine.onDispenseCommand(dispenseId);
        if (decision == CommandDecision::IGNORE_DUPLICATE_OR_LOCKED) {
            // Re-publish persisted state so backend stays synchronized on QoS 1 duplicates or UNKNOWN lock.
            if (stateMachine.state() == DispenseState::UNKNOWN && !stateMachine.lastDispenseId().empty()) {
                publishDispenseTelemetry(
                    stateMachine.lastDispenseId().c_str(),
                    "UNKNOWN",
                    "LOCKED_UNKNOWN"
                );
            } else if (dispenseId == stateMachine.lastDispenseId() && !dispenseId.empty()) {
                publishDispenseTelemetry(
                    dispenseId.c_str(),
                    stateToString(stateMachine.state()),
                    "DUPLICATE_IGNORED"
                );
            } else if (stateMachine.hasProcessedId(dispenseId)) {
                publishHeartbeat("duplicate_history_ignored");
            }
            return;
        }

        // State ACTUATING + dispense_id are now persisted in NVS before moving actuator.
        publishDispenseTelemetry(dispenseId.c_str(), "ACTUATING", "ACTUATOR_STARTED");

        bool itemDetected = runActuatorAndAwaitIr();
        DispenseState finalState = stateMachine.completeActuation(itemDetected);

        publishDispenseTelemetry(
            dispenseId.c_str(),
            stateToString(finalState),
            itemDetected ? "ITEM_DETECTED" : "NO_DROP_DETECTED"
        );

        stateMachine.resetForNextCycleIfTerminal();
    }
}

void ensureWifiConnected() {
    if (WiFi.status() == WL_CONNECTED) {
        return;
    }
    WiFi.mode(WIFI_STA);
    WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
    while (WiFi.status() != WL_CONNECTED) {
        delay(500);
    }
}

void ensureMqttConnected() {
    if (mqttClient.connected()) {
        return;
    }

    String clientId = String("esp32-") + MACHINE_CODE;
    String lwtPayload = String("{\"machine_code\":\"") + MACHINE_CODE + "\",\"status\":\"offline\"}";
    bool hasUsername = (MQTT_USERNAME[0] != '\0');

    while (!mqttClient.connected()) {
        // Persistent session (cleanSession = false) preserves queued QoS 1 commands across drops.
        mqttClient.setOptions(15, false, 2000);
        mqttClient.setWill(telemetryHeartbeatTopic.c_str(), lwtPayload.c_str(), false, MQTT_QOS);

        bool ok = hasUsername
            ? mqttClient.connect(clientId.c_str(), MQTT_USERNAME, MQTT_PASSWORD)
            : mqttClient.connect(clientId.c_str());

        if (ok) {
            mqttClient.subscribe(cmdDispenseTopic.c_str(), MQTT_QOS);
            mqttClient.subscribe(cmdReconcileTopic.c_str(), MQTT_QOS);
            publishHeartbeat("online");

            if (pendingUnknownPublish && !stateMachine.lastDispenseId().empty()) {
                if (publishDispenseTelemetry(
                    stateMachine.lastDispenseId().c_str(),
                    "UNKNOWN",
                    "BOOT_POWER_LOSS"
                )) {
                    pendingUnknownPublish = false;
                }
            }
        } else {
            delay(2000);
        }
    }
}

void setup() {
    Serial.begin(115200);
    pinMode(PIN_ACTUATOR, OUTPUT);
    digitalWrite(PIN_ACTUATOR, LOW);
    pinMode(PIN_IR_SENSOR, IR_ACTIVE_LOW ? INPUT_PULLUP : INPUT);

    nvsStorage.begin();
    DispenseState bootState = stateMachine.recoverOnBoot();
    if (bootState == DispenseState::UNKNOWN) {
        // Power/network lost while ACTUATING -> hold in UNKNOWN until operator reconciles.
        pendingUnknownPublish = true;
    }

#if MQTT_USE_TLS
#ifdef MQTT_CA_CERT
    if (MQTT_CA_CERT[0] != '\0') {
        wifiClient.setCACert(MQTT_CA_CERT);
    }
#endif
#if MQTT_TLS_INSECURE
    wifiClient.setInsecure();
#endif
#endif

    mqttClient.begin(MQTT_HOST, MQTT_PORT, wifiClient);
    mqttClient.onMessage(onMqttMessage);
}

void loop() {
    ensureWifiConnected();
    ensureMqttConnected();
    mqttClient.loop();

    if (millis() - lastHeartbeatAt >= HEARTBEAT_INTERVAL_MS) {
        lastHeartbeatAt = millis();
        publishHeartbeat("online");
    }
}
