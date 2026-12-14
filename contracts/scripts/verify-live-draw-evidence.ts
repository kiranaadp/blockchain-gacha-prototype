import { writeFileSync } from "node:fs";
import { parseEventLogs } from "viem";
import { network } from "hardhat";

function requiredEnv(name: string): string {
  const value = process.env[name]?.trim();
  if (!value) throw new Error(`Missing required environment variable: ${name}`);
  return value;
}

function normalizedHex(value: string, label: string): `0x${string}` {
  if (!/^0x[0-9a-fA-F]{64}$/.test(value)) {
    throw new Error(`${label} must be a 32-byte 0x-prefixed hex value.`);
  }
  return value as `0x${string}`;
}

const contractAddress = requiredEnv("GACHA_CONTRACT_ADDRESS") as `0x${string}`;
const pullId = normalizedHex(requiredEnv("LIVE_PULL_ID"), "LIVE_PULL_ID");
const requestTxHash = normalizedHex(requiredEnv("LIVE_REQUEST_TX_HASH"), "LIVE_REQUEST_TX_HASH");
const fulfillmentTxHash = normalizedHex(requiredEnv("LIVE_FULFILLMENT_TX_HASH"), "LIVE_FULFILLMENT_TX_HASH");
const outputPath = process.env.LIVE_DRAW_EVIDENCE_OUTPUT?.trim() || "live-draw-chain-evidence.json";

const { viem } = await network.create();
const publicClient = await viem.getPublicClient();
const chainId = await publicClient.getChainId();
if (chainId !== 84532) {
  throw new Error(`Expected Base Sepolia chain ID 84532, received ${chainId}.`);
}

const gacha = await viem.getContractAt("GachaAuditDraw", contractAddress);
const [requestReceipt, fulfillmentReceipt] = await Promise.all([
  publicClient.getTransactionReceipt({ hash: requestTxHash }),
  publicClient.getTransactionReceipt({ hash: fulfillmentTxHash }),
]);

if (requestReceipt.status !== "success") throw new Error("requestDraw transaction did not succeed.");
if (fulfillmentReceipt.status !== "success") throw new Error("VRF fulfillment transaction did not succeed.");

const contractAddressLower = gacha.address.toLowerCase();
const requestContractLogs = requestReceipt.logs.filter(
  (log) => log.address.toLowerCase() === contractAddressLower,
);
const fulfillmentContractLogs = fulfillmentReceipt.logs.filter(
  (log) => log.address.toLowerCase() === contractAddressLower,
);

const requestEvents = parseEventLogs({
  abi: gacha.abi,
  logs: requestContractLogs,
  eventName: "DrawRequested",
  strict: true,
}).filter((event) => event.args.pullId.toLowerCase() === pullId.toLowerCase());

const fulfillmentEvents = parseEventLogs({
  abi: gacha.abi,
  logs: fulfillmentContractLogs,
  eventName: "DrawFulfilled",
  strict: true,
}).filter((event) => event.args.pullId.toLowerCase() === pullId.toLowerCase());

if (requestEvents.length !== 1) {
  throw new Error(`Expected exactly one DrawRequested event for ${pullId}; received ${requestEvents.length}.`);
}
if (fulfillmentEvents.length !== 1) {
  throw new Error(`Expected exactly one DrawFulfilled event for ${pullId}; received ${fulfillmentEvents.length}.`);
}

const requested = requestEvents[0];
const fulfilledEvent = fulfillmentEvents[0];
if (requested.args.requestId !== fulfilledEvent.args.requestId) {
  throw new Error("DrawRequested and DrawFulfilled events refer to different VRF request IDs.");
}

const draw = await gacha.read.getDraw([pullId]);
if (draw.status !== 2) throw new Error(`On-chain draw status is ${draw.status}; expected FULFILLED (2).`);
if (draw.vrfRequestId !== requested.args.requestId) {
  throw new Error("Stored draw VRF request ID does not match the DrawRequested event.");
}
if (draw.randomWord !== fulfilledEvent.args.randomWord) {
  throw new Error("Stored random word does not match the DrawFulfilled event.");
}
if (draw.prizeId.toLowerCase() !== fulfilledEvent.args.prizeId.toLowerCase()) {
  throw new Error("Stored prize ID does not match the DrawFulfilled event.");
}
if (draw.configVersion !== fulfilledEvent.args.version || draw.configHash.toLowerCase() !== fulfilledEvent.args.configHash.toLowerCase()) {
  throw new Error("Stored configuration version/hash does not match the DrawFulfilled event.");
}

const expectedPrizeId = await gacha.read.previewPrizeForRandomWord([
  draw.configVersion,
  draw.randomWord,
]);
if (expectedPrizeId.toLowerCase() !== draw.prizeId.toLowerCase()) {
  throw new Error("Contract preview does not reproduce the stored prize ID.");
}

const [requestBlock, fulfillmentBlock] = await Promise.all([
  publicClient.getBlock({ blockNumber: requestReceipt.blockNumber }),
  publicClient.getBlock({ blockNumber: fulfillmentReceipt.blockNumber }),
]);

const requestL1Fee = (requestReceipt as typeof requestReceipt & { l1Fee?: bigint }).l1Fee;
const fulfillmentL1Fee = (fulfillmentReceipt as typeof fulfillmentReceipt & { l1Fee?: bigint }).l1Fee;
const result = {
  experiment: "read_only_live_base_sepolia_draw_verification",
  verified: true,
  chain_id: chainId,
  contract_address: gacha.address,
  pull_id: pullId,
  request: {
    transaction_hash: requestTxHash,
    block_number: requestReceipt.blockNumber.toString(),
    block_timestamp: requestBlock.timestamp.toString(),
    status: requestReceipt.status,
    gas_used: requestReceipt.gasUsed.toString(),
    effective_gas_price_wei: requestReceipt.effectiveGasPrice.toString(),
    l1_fee_wei: requestL1Fee?.toString() ?? null,
    event_player: requested.args.player,
    event_machine_id: requested.args.machineId,
    event_config_version: requested.args.version.toString(),
    vrf_request_id: requested.args.requestId.toString(),
  },
  fulfillment: {
    transaction_hash: fulfillmentTxHash,
    block_number: fulfillmentReceipt.blockNumber.toString(),
    block_timestamp: fulfillmentBlock.timestamp.toString(),
    status: fulfillmentReceipt.status,
    gas_used: fulfillmentReceipt.gasUsed.toString(),
    effective_gas_price_wei: fulfillmentReceipt.effectiveGasPrice.toString(),
    l1_fee_wei: fulfillmentL1Fee?.toString() ?? null,
    vrf_request_id: fulfilledEvent.args.requestId.toString(),
    random_word: fulfilledEvent.args.randomWord.toString(),
    prize_id: fulfilledEvent.args.prizeId,
    config_version: fulfilledEvent.args.version.toString(),
    config_hash: fulfilledEvent.args.configHash,
  },
  stored_draw: {
    status: "FULFILLED",
    vrf_request_id: draw.vrfRequestId.toString(),
    random_word: draw.randomWord.toString(),
    prize_id: draw.prizeId,
    config_version: draw.configVersion.toString(),
    config_hash: draw.configHash,
  },
  prize_preview_match: true,
  block_interval: (fulfillmentReceipt.blockNumber - requestReceipt.blockNumber).toString(),
  block_timestamp_interval_seconds: (fulfillmentBlock.timestamp - requestBlock.timestamp).toString(),
  limitations: [
    "Read-only on-chain verification; this script does not submit transactions or trigger fulfillment.",
    "This verifies draw request, fulfillment, stored state, and deterministic prize preview on Base Sepolia.",
    "It does not prove that a Midtrans settlement funded the same Laravel wallet; use the backend read-only verifier and match the same order/user/wallet/Pull IDs.",
    "It does not calculate Rupiah cost; use complete coordinator billing and subscription-delta evidence plus dated FX rates.",
    "Physical prize dispensing is outside this verification.",
  ],
};
writeFileSync(outputPath, JSON.stringify(result, null, 2));
console.log(JSON.stringify({ output: outputPath, ...result }, null, 2));
