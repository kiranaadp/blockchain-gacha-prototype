import net from "node:net";
import readline from "node:readline";
import Aedes from "aedes";
import mqtt from "mqtt";

const mode = process.argv.includes("--self-test") ? "self-test" : "serve";
const prefix = "gacha";
const machineCode = "GACHA-001";

function startBroker() {
  const broker = new Aedes();
  const recordedPublishes = [];
  let pubackCount = 0;

  broker.on("publish", (packet, client) => {
    // Ignore internal $SYS topics
    if (!packet.topic || packet.topic.startsWith("$SYS/")) {
      return;
    }
    recordedPublishes.push({
      clientId: client ? client.id : "broker",
      topic: packet.topic,
      qos: packet.qos,
      retain: packet.retain,
      payload: packet.payload ? packet.payload.toString("utf8") : "",
    });
  });

  broker.on("ack", (_packet, _client) => {
    pubackCount += 1;
  });

  const server = net.createServer(broker.handle);

  return new Promise((resolve, reject) => {
    server.once("error", reject);
    server.listen(0, "127.0.0.1", () => {
      const addr = server.address();
      resolve({
        broker,
        server,
        port: addr.port,
        getStats: () => ({
          published: recordedPublishes,
          pubacks: pubackCount,
        }),
        close: () =>
          new Promise((res) => {
            broker.close(() => {
              server.close(() => res());
            });
          }),
      });
    });
  });
}

function connectSimulatedEsp32(port) {
  const seenDispenseIds = new Set();
  const cmdDispenseTopic = `${prefix}/${machineCode}/cmd/dispense`;
  const cmdReconcileTopic = `${prefix}/${machineCode}/cmd/reconcile`;
  const telemetryDispenseTopic = `${prefix}/${machineCode}/telemetry/dispense`;
  const telemetryHeartbeatTopic = `${prefix}/${machineCode}/telemetry/heartbeat`;

  const client = mqtt.connect(`mqtt://127.0.0.1:${port}`, {
    clientId: `esp32-${machineCode}`,
    clean: false,
    keepalive: 15,
    reconnectPeriod: 0,
    will: {
      topic: telemetryHeartbeatTopic,
      payload: JSON.stringify({ machine_code: machineCode, status: "offline" }),
      qos: 1,
      retain: false,
    },
  });

  const receivedCommands = [];

  client.on("message", (topic, buf, packet) => {
    let data;
    try {
      data = JSON.parse(buf.toString("utf8"));
    } catch {
      return;
    }

    receivedCommands.push({ topic, qos: packet.qos, data });

    if (topic === cmdDispenseTopic && data.dispense_id) {
      if (seenDispenseIds.has(data.dispense_id)) {
        client.publish(
          telemetryDispenseTopic,
          JSON.stringify({
            dispense_id: data.dispense_id,
            machine_code: machineCode,
            status: "DISPENSED",
            sensor_result: "DUPLICATE_IGNORED",
          }),
          { qos: 1, retain: false },
        );
        return;
      }

      seenDispenseIds.add(data.dispense_id);
      client.publish(
        telemetryDispenseTopic,
        JSON.stringify({
          dispense_id: data.dispense_id,
          machine_code: machineCode,
          status: "ACTUATING",
          sensor_result: "ACTUATOR_STARTED",
        }),
        { qos: 1, retain: false },
      );

      setTimeout(() => {
        if (!client.connected) return;
        client.publish(
          telemetryDispenseTopic,
          JSON.stringify({
            dispense_id: data.dispense_id,
            machine_code: machineCode,
            status: "DISPENSED",
            sensor_result: "ITEM_DETECTED",
          }),
          { qos: 1, retain: false },
        );
      }, 40);
    }
  });

  const readyPromise = new Promise((resolve, reject) => {
    client.once("error", reject);
    client.once("connect", () => {
      client.subscribe(
        [cmdDispenseTopic, cmdReconcileTopic],
        { qos: 1 },
        (err) => {
          if (err) return reject(err);
          client.publish(
            telemetryHeartbeatTopic,
            JSON.stringify({
              machine_code: machineCode,
              status: "online",
              fsm_state: "IDLE",
            }),
            { qos: 1, retain: false },
            (pubErr) => {
              if (pubErr) return reject(pubErr);
              resolve();
            },
          );
        },
      );
    });
  });

  return { client, readyPromise, receivedCommands };
}

async function runServeMode() {
  const b = await startBroker();
  const device = connectSimulatedEsp32(b.port);
  await device.readyPromise;

  process.stdout.write(`${JSON.stringify({ event: "READY", port: b.port })}\n`);

  const rl = readline.createInterface({ input: process.stdin, crlfDelay: Infinity });
  for await (const line of rl) {
    const cmd = line.trim();
    if (cmd === "STATS") {
      process.stdout.write(`${JSON.stringify({ event: "STATS", ...b.getStats() })}\n`);
    } else if (cmd === "STOP") {
      device.client.end(true);
      await b.close();
      process.stdout.write(`${JSON.stringify({ event: "STOPPED" })}\n`);
      process.exit(0);
    }
  }
}

async function runSelfTestMode() {
  const b = await startBroker();
  try {
    // 1. Connect ESP32 with clean=false and subscribe QoS 1
    const esp1 = connectSimulatedEsp32(b.port);
    await esp1.readyPromise;

    // 2. Connect backend publisher & telemetry subscriber at QoS 1
    const backend = mqtt.connect(`mqtt://127.0.0.1:${b.port}`, {
      clientId: "gacha-backend-selftest",
      clean: true,
    });
    const telemetryEvents = [];
    backend.on("message", (topic, buf) => {
      telemetryEvents.push({ topic, payload: JSON.parse(buf.toString("utf8")) });
    });
    await new Promise((res, rej) => {
      backend.once("error", rej);
      backend.once("connect", () => {
        backend.subscribe(`${prefix}/+/telemetry/#`, { qos: 1 }, (err) => (err ? rej(err) : res()));
      });
    });

    await new Promise((res, rej) => {
      backend.publish(
        `${prefix}/${machineCode}/cmd/dispense`,
        JSON.stringify({ dispense_id: "0xonline01", machine_code: machineCode }),
        { qos: 1, retain: false },
        (err) => (err ? rej(err) : res()),
      );
    });
    await new Promise((res) => setTimeout(res, 150));

    // 3. Disconnect ESP32 cleanly (keep persistent session), publish cmd while offline, reconnect
    await new Promise((res) => esp1.client.end(false, {}, res));
    await new Promise((res, rej) => {
      backend.publish(
        `${prefix}/${machineCode}/cmd/dispense`,
        JSON.stringify({ dispense_id: "0xoffline02", machine_code: machineCode }),
        { qos: 1, retain: false },
        (err) => (err ? rej(err) : res()),
      );
    });

    const esp2 = connectSimulatedEsp32(b.port);
    await esp2.readyPromise;
    await new Promise((res) => setTimeout(res, 200));

    const stats = b.getStats();
    const qos1Topics = stats.published.filter((p) => p.qos === 1).map((p) => p.topic);
    const offlineDelivered = esp2.receivedCommands.some(
      (c) => c.data.dispense_id === "0xoffline02" && c.qos === 1,
    );

    const summary = {
      passed:
        offlineDelivered &&
        stats.pubacks >= 5 &&
        qos1Topics.includes(`${prefix}/${machineCode}/cmd/dispense`) &&
        qos1Topics.includes(`${prefix}/${machineCode}/telemetry/dispense`),
      offline_persistent_session_redelivery: offlineDelivered,
      total_pubacks: stats.pubacks,
      qos1_message_count: stats.published.filter((p) => p.qos === 1).length,
      all_wire_qos: [...new Set(stats.published.map((p) => p.qos))],
    };

    console.log(JSON.stringify(summary, null, 2));
    if (!summary.passed) {
      process.exitCode = 1;
    }

    esp2.client.end(true);
    backend.end(true);
  } finally {
    await b.close();
  }
}

if (mode === "self-test") {
  await runSelfTestMode();
} else {
  await runServeMode();
}
