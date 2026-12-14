import { randomBytes } from "node:crypto";
import { writeFileSync } from "node:fs";
import { performance } from "node:perf_hooks";
import { keccak256, parseAbi, stringToHex } from "viem";
import { generatePrivateKey, privateKeyToAccount } from "viem/accounts";
import { network } from "hardhat";

const TYPES = {
  PullAuthorization: [
    { name: "pullId", type: "bytes32" },
    { name: "player", type: "address" },
    { name: "machineId", type: "bytes32" },
    { name: "machineNonce", type: "bytes32" },
    { name: "configVersion", type: "uint64" },
    { name: "priceIdr", type: "uint256" },
    { name: "deadline", type: "uint64" },
  ],
} as const;

function requiredEnv(name: string): string {
  const value = process.env[name]?.trim();
  if (!value) throw new Error(`Missing required environment variable: ${name}`);
  return value;
}

function sleep(ms: number): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

function percentile(values: number[], p: number): number | null {
  if (values.length === 0) return null;
  const sorted = [...values].sort((a, b) => a - b);
  const index = Math.max(0, Math.min(sorted.length - 1, Math.ceil((p / 100) * sorted.length) - 1));
  return sorted[index];
}

const contractAddress = requiredEnv("GACHA_CONTRACT_ADDRESS") as `0x${string}`;
const sampleCount = Number(process.env.VRF_BATCH_SAMPLES ?? "30");
const timeoutMs = Number(process.env.VRF_POLL_TIMEOUT_MS ?? "300000");
const pollIntervalMs = Number(process.env.VRF_POLL_INTERVAL_MS ?? "3000");
const machineCode = process.env.INITIAL_MACHINE_CODE?.trim() || "GACHA-001";
const outputPath = process.env.VRF_BATCH_OUTPUT?.trim() || "vrf-batch-results.json";

if (!Number.isInteger(sampleCount) || sampleCount < 1 || sampleCount > 50) {
  throw new Error("VRF_BATCH_SAMPLES must be an integer between 1 and 50.");
}
if (!Number.isFinite(timeoutMs) || timeoutMs <= 0 || !Number.isFinite(pollIntervalMs) || pollIntervalMs <= 0) {
  throw new Error("VRF polling timeout and interval must be positive numbers.");
}

const { viem } = await network.create();
const publicClient = await viem.getPublicClient();
const [relayer, fallbackPlayer] = await viem.getWalletClients();
const chainId = await publicClient.getChainId();
if (chainId !== 84532) throw new Error(`Expected Base Sepolia (84532), received chain ID ${chainId}.`);

const playerAccount = process.env.TEST_PLAYER_PRIVATE_KEY?.trim()
  ? privateKeyToAccount(process.env.TEST_PLAYER_PRIVATE_KEY.trim() as `0x${string}`)
  : fallbackPlayer
    ? fallbackPlayer.account
    : privateKeyToAccount(generatePrivateKey());

const backendSigner = process.env.BACKEND_SIGNER_KEY?.trim()
  ? privateKeyToAccount(process.env.BACKEND_SIGNER_KEY.trim() as `0x${string}`)
  : relayer.account;

if (!playerAccount.signTypedData || !backendSigner.signTypedData) {
  throw new Error("Both player and backend signer accounts must support local EIP-712 signing.");
}
const signPlayerTypedData = playerAccount.signTypedData.bind(playerAccount);
const signBackendTypedData = backendSigner.signTypedData.bind(backendSigner);

const gacha = await viem.getContractAt("GachaAuditDraw", contractAddress);
const coordinatorAddress = await gacha.read.s_vrfCoordinator();
const subscriptionId = BigInt(requiredEnv("VRF_SUBSCRIPTION_ID"));
const coordinatorAbi = parseAbi([
  "function getSubscription(uint256 subId) external view returns (uint96 balance, uint96 nativeBalance, uint64 reqCount, address owner, address[] consumers)",
  "event RandomWordsFulfilled(uint256 indexed requestId, uint256 outputSeed, uint256 indexed subId, uint96 payment, bool nativePayment, bool success, bool onlyPremium)",
]);
const readSubscription = async () => publicClient.readContract({
  address: coordinatorAddress,
  abi: coordinatorAbi,
  functionName: "getSubscription",
  args: [subscriptionId],
});
const activeConfigVersion = await gacha.read.activeConfigVersion();
if (activeConfigVersion === 0n) throw new Error("No active prize configuration is available.");

const machineId = keccak256(stringToHex(machineCode));
if (!(await gacha.read.isMachineActive([machineId]))) {
  throw new Error(`Machine ${machineCode} is not active on the target contract.`);
}

const domain = {
  name: "GachaAuditDraw",
  version: "1",
  chainId,
  verifyingContract: gacha.address,
} as const;

const results: Array<Record<string, unknown>> = [];
const persist = () => writeFileSync(outputPath, JSON.stringify({
  experiment: "repeated_live_base_sepolia_vrf",
  network: "Base Sepolia",
  chain_id: chainId,
  contract: gacha.address,
  machine_code: machineCode,
  config_version: activeConfigVersion.toString(),
  target_samples: sampleCount,
  latency_definition: "monotonic time from immediately before requestDraw submission until the first poll observes FULFILLED",
  poll_interval_ms: pollIntervalMs,
  timeout_ms_per_sample: timeoutMs,
  samples: results,
  summary: {
    completed: results.filter((r) => r.status === "FULFILLED").length,
    failed_or_pending: results.filter((r) => r.status !== "FULFILLED").length,
    latency_mean_ms: (() => {
      const xs = results.filter((r) => r.status === "FULFILLED").map((r) => Number(r.latency_ms));
      return xs.length ? Number((xs.reduce((a, b) => a + b, 0) / xs.length).toFixed(2)) : null;
    })(),
    latency_median_ms: percentile(results.filter((r) => r.status === "FULFILLED").map((r) => Number(r.latency_ms)), 50),
    latency_p95_ms: percentile(results.filter((r) => r.status === "FULFILLED").map((r) => Number(r.latency_ms)), 95),
  },
  limitations: [
    "This script submits direct testnet contract draws; it does not integrate Midtrans payment settlement or the Laravel wallet ledger.",
    "The measured duration is client-observed request-to-fulfillment-detection latency and includes polling delay.",
    "Testnet results are not production latency or cost measurements.",
    "The script requires an authorized relayer, a funded Chainlink VRF subscription, and a registered active machine.",
    "Private keys are read from environment variables and are never written to the output file.",
  ],
}, null, 2));

console.log(`Starting ${sampleCount} sequential Base Sepolia VRF draws.`);
console.log(`Contract: ${gacha.address}; config version: ${activeConfigVersion}; machine: ${machineCode}`);

for (let index = 0; index < sampleCount; index += 1) {
  const pullId = `0x${randomBytes(32).toString("hex")}` as `0x${string}`;
  const machineNonce = `0x${randomBytes(32).toString("hex")}` as `0x${string}`;
  const latestBlock = await publicClient.getBlock();
  const auth = {
    pullId,
    player: playerAccount.address,
    machineId,
    machineNonce,
    configVersion: activeConfigVersion,
    priceIdr: 10_000n,
    deadline: latestBlock.timestamp + 600n,
  };

  const playerSig = await signPlayerTypedData({
    domain, types: TYPES, primaryType: "PullAuthorization", message: auth,
  });
  const backendSig = await signBackendTypedData({
    domain, types: TYPES, primaryType: "PullAuthorization", message: auth,
  });

  const subscriptionBefore = await readSubscription();
  const startedAt = new Date().toISOString();
  const started = performance.now();
  let requestHash: `0x${string}` | null = null;

  try {
    requestHash = await gacha.write.requestDraw([auth, playerSig, backendSig], {
      account: relayer.account,
    });
    const requestReceipt = await publicClient.waitForTransactionReceipt({ hash: requestHash });
    const pending = await gacha.read.getDraw([pullId]);
    const deadline = Date.now() + timeoutMs;
    let fulfilled = false;
    let draw = pending;

    while (Date.now() < deadline) {
      draw = await gacha.read.getDraw([pullId]);
      if (draw.status === 2) {
        fulfilled = true;
        break;
      }
      if (draw.status === 3) throw new Error("Draw was cancelled before VRF fulfillment.");
      await sleep(pollIntervalMs);
    }

    if (!fulfilled) {
      const subscriptionAfterTimeout = await readSubscription();
      const record = {
        sample: index + 1,
        status: "PENDING_OR_TIMEOUT",
        started_at: startedAt,
        pull_id: pullId,
        request_tx_hash: requestHash,
        request_block: requestReceipt.blockNumber.toString(),
        request_gas_used: requestReceipt.gasUsed.toString(),
        vrf_request_id: pending.vrfRequestId.toString(),
        subscription_link_balance_before_juels: subscriptionBefore[0].toString(),
        subscription_link_balance_after_juels: subscriptionAfterTimeout[0].toString(),
        subscription_native_balance_before_wei: subscriptionBefore[1].toString(),
        subscription_native_balance_after_wei: subscriptionAfterTimeout[1].toString(),
        timeout_ms: timeoutMs,
      };
      results.push(record);
      persist();
      console.error(`Sample ${index + 1} timed out; partial results saved to ${outputPath}.`);
      break;
    }

    const latencyMs = Number((performance.now() - started).toFixed(2));
    const events = await publicClient.getContractEvents({
      address: gacha.address,
      abi: gacha.abi,
      eventName: "DrawFulfilled",
      args: { pullId },
      fromBlock: requestReceipt.blockNumber,
      strict: true,
    });
    const fulfillmentEvent = events[0];
    if (!fulfillmentEvent?.transactionHash) {
      throw new Error("Draw reached FULFILLED but its DrawFulfilled transaction event was not found.");
    }

    const fulfillmentReceipt = await publicClient.getTransactionReceipt({
      hash: fulfillmentEvent.transactionHash,
    });
    const coordinatorFulfillmentEvents = await publicClient.getContractEvents({
      address: coordinatorAddress,
      abi: coordinatorAbi,
      eventName: "RandomWordsFulfilled",
      args: { requestId: draw.vrfRequestId },
      fromBlock: fulfillmentReceipt.blockNumber,
      toBlock: fulfillmentReceipt.blockNumber,
      strict: true,
    });
    const coordinatorFulfillment = coordinatorFulfillmentEvents[0];
    if (!coordinatorFulfillment) {
      throw new Error("Coordinator RandomWordsFulfilled billing event was not found in the fulfillment receipt block.");
    }
    if (!coordinatorFulfillment.args.success) {
      throw new Error("Coordinator RandomWordsFulfilled event reports success=false.");
    }
    if (coordinatorFulfillment.args.subId !== subscriptionId) {
      throw new Error("Coordinator fulfillment event subscription ID does not match the configured subscription.");
    }

    const subscriptionAfter = await readSubscription();
    const expectedPrize = await gacha.read.previewPrizeForRandomWord([
      draw.configVersion,
      draw.randomWord,
    ]);

    results.push({
      sample: index + 1,
      status: "FULFILLED",
      started_at: startedAt,
      completed_at: new Date().toISOString(),
      pull_id: pullId,
      request_tx_hash: requestHash,
      request_block: requestReceipt.blockNumber.toString(),
      request_gas_used: requestReceipt.gasUsed.toString(),
      request_effective_gas_price_wei: requestReceipt.effectiveGasPrice.toString(),
      request_l1_fee_wei: String((requestReceipt as typeof requestReceipt & { l1Fee?: bigint }).l1Fee ?? ""),
      fulfillment_tx_hash: fulfillmentEvent.transactionHash,
      fulfillment_block: fulfillmentReceipt.blockNumber.toString(),
      fulfillment_gas_used: fulfillmentReceipt.gasUsed.toString(),
      fulfillment_effective_gas_price_wei: fulfillmentReceipt.effectiveGasPrice.toString(),
      fulfillment_l1_fee_wei: String((fulfillmentReceipt as typeof fulfillmentReceipt & { l1Fee?: bigint }).l1Fee ?? ""),
      subscription_link_balance_before_juels: subscriptionBefore[0].toString(),
      subscription_link_balance_after_juels: subscriptionAfter[0].toString(),
      subscription_link_billed_juels: (subscriptionBefore[0] - subscriptionAfter[0]).toString(),
      subscription_native_balance_before_wei: subscriptionBefore[1].toString(),
      subscription_native_balance_after_wei: subscriptionAfter[1].toString(),
      subscription_native_billed_wei: (subscriptionBefore[1] - subscriptionAfter[1]).toString(),
      coordinator_request_id: coordinatorFulfillment.args.requestId.toString(),
      coordinator_sub_id: coordinatorFulfillment.args.subId.toString(),
      coordinator_payment: coordinatorFulfillment.args.payment.toString(),
      coordinator_native_payment: coordinatorFulfillment.args.nativePayment,
      coordinator_fulfillment_success: coordinatorFulfillment.args.success,
      coordinator_only_premium: coordinatorFulfillment.args.onlyPremium,
      vrf_request_id: draw.vrfRequestId.toString(),
      random_word: draw.randomWord.toString(),
      prize_id: draw.prizeId,
      config_hash: draw.configHash,
      preview_match: draw.prizeId === expectedPrize,
      preview_expected_prize_id: expectedPrize,
      latency_ms: latencyMs,
    });
    persist();
    if (draw.prizeId !== expectedPrize) {
      throw new Error(`On-chain prize ${draw.prizeId} does not match preview ${expectedPrize}.`);
    }
    console.log(`[${index + 1}/${sampleCount}] FULFILLED in ${latencyMs} ms; request ${requestHash}`);
  } catch (error) {
    results.push({
      sample: index + 1,
      status: "FAILED",
      started_at: startedAt,
      pull_id: pullId,
      request_tx_hash: requestHash,
      error: error instanceof Error ? error.message : String(error),
    });
    persist();
    console.error(`Sample ${index + 1} failed; partial results saved to ${outputPath}.`);
    throw error;
  }
}

persist();
console.log(`Saved VRF batch evidence to ${outputPath}`);
