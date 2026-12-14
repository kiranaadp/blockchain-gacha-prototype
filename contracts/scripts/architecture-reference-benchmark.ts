import { randomBytes } from "node:crypto";
import { writeFileSync } from "node:fs";
import { performance } from "node:perf_hooks";
import { encodePacked, keccak256, stringToHex } from "viem";
import { network } from "hardhat";

const WARMUP = Number(process.env.BENCHMARK_WARMUP ?? "20");
const SAMPLES = Number(process.env.BENCHMARK_SAMPLES ?? "100");
const OUTPUT = process.env.ARCH_BENCHMARK_OUTPUT?.trim() || "architecture-benchmark-results.json";

if (!Number.isInteger(WARMUP) || WARMUP < 0 || WARMUP > 1000) throw new Error("BENCHMARK_WARMUP must be an integer between 0 and 1000.");
if (!Number.isInteger(SAMPLES) || SAMPLES < 10 || SAMPLES > 1000) throw new Error("BENCHMARK_SAMPLES must be an integer between 10 and 1000.");

const percentile = (values: number[], p: number): number | null => {
  if (values.length === 0) return null;
  const sorted = [...values].sort((a, b) => a - b);
  return sorted[Math.max(0, Math.min(sorted.length - 1, Math.ceil(p / 100 * sorted.length) - 1))];
};
const median = (values: number[]): number | null => {
  if (values.length === 0) return null;
  const sorted = [...values].sort((a, b) => a - b);
  const middle = Math.floor(sorted.length / 2);
  const value = sorted.length % 2 === 0
    ? (sorted[middle - 1] + sorted[middle]) / 2
    : sorted[middle];
  // Round positive latencies to three decimals with half-up behavior despite binary floating-point representation.
  return Math.round((value + Number.EPSILON) * 1000) / 1000;
};
const summarize = (values: number[]) => {
  if (values.length === 0) return { count: 0, mean: null, median: null, p95: null, min: null, max: null, stddev: null };
  const mean = values.reduce((sum, value) => sum + value, 0) / values.length;
  // Sample standard deviation (n - 1), consistent with the Student-t confidence intervals.
  const variance = values.reduce((sum, value) => sum + (value - mean) ** 2, 0) / Math.max(1, values.length - 1);
  return {
    count: values.length,
    mean: Number(mean.toFixed(3)),
    median: median(values),
    p95: percentile(values, 95),
    min: Number(Math.min(...values).toFixed(3)),
    max: Number(Math.max(...values).toFixed(3)),
    stddev: Number(Math.sqrt(variance).toFixed(3)),
  };
};
const randomBytes32 = (): `0x${string}` => `0x${randomBytes(32).toString("hex")}`;

const connection = await network.create({ network: "hardhatOp", chainType: "op" });
const { viem } = connection;
const publicClient = await viem.getPublicClient();
const [admin, proposer, executor, machineAdmin, relayer, backendSigner, , , player] = await viem.getWalletClients();
const chainId = await publicClient.getChainId();

const prizeIds = [
  keccak256(stringToHex("PRIZE_COMMON")),
  keccak256(stringToHex("PRIZE_RARE")),
  keccak256(stringToHex("PRIZE_SSR")),
] as const;
const weights = [70, 25, 5] as const;
const manifestHash = keccak256(stringToHex('{"version":1,"weights":[70,25,5],"benchmark":"architecture-reference"}'));
const machineId = keccak256(stringToHex("GACHA-BENCHMARK-001"));

const commitReveal = await viem.deployContract("CommitRevealReference", [prizeIds, weights]);

const coordinator = await viem.deployContract("LocalVRFCoordinatorV2_5Mock", [10n ** 15n, 10n ** 9n, 10n ** 15n]);
const createSubHash = await coordinator.write.createSubscription();
await publicClient.waitForTransactionReceipt({ hash: createSubHash });
const subEvents = await publicClient.getContractEvents({
  address: coordinator.address,
  abi: coordinator.abi,
  eventName: "SubscriptionCreated",
  strict: true,
});
const subId = subEvents[0]?.args.subId;
if (subId === undefined) throw new Error("Local Chainlink mock subscription was not created.");
// The local mock bills each fulfillment from the subscription; fund enough for all 120 draws.
const mockFunding = 10_000n * 10n ** 18n;
await coordinator.write.fundSubscription([subId, mockFunding]);
const fundedSubscription = await coordinator.read.getSubscription([subId]);
const [fundedLinkBalance] = fundedSubscription;
if (fundedLinkBalance < mockFunding) {
  throw new Error(`Local VRF mock subscription funding mismatch: expected at least ${mockFunding}, received ${fundedLinkBalance}.`);
}

const gacha = await viem.deployContract("GachaAuditDraw", [
  admin.account.address,
  coordinator.address,
  {
    keyHash: keccak256(stringToHex("LOCAL_BENCHMARK_KEY_HASH")),
    subId,
    requestConfirmations: 3,
    callbackGasLimit: 250_000,
    numWords: 1,
    nativePayment: false,
  },
  60n,
  0n,
]);
await coordinator.write.addConsumer([subId, gacha.address]);
const [, , , , consumers] = await coordinator.read.getSubscription([subId]);
if (!consumers.some((consumer) => consumer.toLowerCase() === gacha.address.toLowerCase())) {
  throw new Error(`Local VRF mock subscription ${subId} does not list the GachaAuditDraw consumer.`);
}
console.log(`Local VRF mock subscription ready: ${subId}; LINK balance=${fundedLinkBalance}; consumers=${consumers.length}.`);

await gacha.write.grantRole([await gacha.read.CONFIG_PROPOSER_ROLE(), proposer.account.address]);
await gacha.write.grantRole([await gacha.read.CONFIG_EXECUTOR_ROLE(), executor.account.address]);
await gacha.write.grantRole([await gacha.read.MACHINE_ADMIN_ROLE(), machineAdmin.account.address]);
await gacha.write.grantRole([await gacha.read.DRAW_RELAYER_ROLE(), relayer.account.address]);
await gacha.write.grantRole([await gacha.read.BACKEND_SIGNER_ROLE(), backendSigner.account.address]);

await gacha.write.proposeConfig(
  [1n, [...prizeIds], [...weights], manifestHash, "local://architecture-benchmark/v1"],
  { account: proposer.account },
);
await gacha.write.activateConfig([1n], { account: executor.account });
await gacha.write.registerMachine([machineId], { account: machineAdmin.account });

const pullAuthorizationTypes = {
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
const domain = {
  name: "GachaAuditDraw",
  version: "1",
  chainId,
  verifyingContract: gacha.address,
} as const;

type Measurement = {
  trial: number;
  latency_ms: number;
  transaction_gas: number[];
  total_gas: number;
};

const commitMeasurements: Measurement[] = [];
const hybridMeasurements: Measurement[] = [];

async function measureCommitReveal(trial: number, save: boolean): Promise<void> {
  const drawId = keccak256(stringToHex(`commit-reveal-benchmark-${trial}-${randomBytes(8).toString("hex")}`));
  const serverSeed = randomBytes32();
  const clientSeed = randomBytes32();
  const commitment = keccak256(encodePacked(["bytes32", "bytes32"], [serverSeed, drawId]));
  const configHash = manifestHash;
  const latest = await publicClient.getBlock();
  const deadline = latest.timestamp + 600n;
  const started = performance.now();

  const commitHash = await commitReveal.write.commitDraw(
    [drawId, player.account.address, commitment, configHash, deadline],
    { account: admin.account },
  );
  const commitReceipt = await publicClient.waitForTransactionReceipt({ hash: commitHash });

  const seedHash = await commitReveal.write.contributeSeed([drawId, clientSeed], { account: player.account });
  const seedReceipt = await publicClient.waitForTransactionReceipt({ hash: seedHash });

  const revealHash = await commitReveal.write.revealDraw([drawId, serverSeed], { account: admin.account });
  const revealReceipt = await publicClient.waitForTransactionReceipt({ hash: revealHash });
  const draw = await commitReveal.read.getDraw([drawId]);
  if (draw.status !== 3 || draw.prizeId === `0x${"0".repeat(64)}`) {
    throw new Error(`Commit-reveal sample ${trial} did not reach REVEALED.`);
  }

  const measurement: Measurement = {
    trial,
    latency_ms: Number((performance.now() - started).toFixed(3)),
    transaction_gas: [Number(commitReceipt.gasUsed), Number(seedReceipt.gasUsed), Number(revealReceipt.gasUsed)],
    total_gas: Number(commitReceipt.gasUsed + seedReceipt.gasUsed + revealReceipt.gasUsed),
  };
  if (save) commitMeasurements.push(measurement);
}

async function measureHybrid(trial: number, save: boolean): Promise<void> {
  const pullId = keccak256(stringToHex(`hybrid-benchmark-${trial}-${randomBytes(8).toString("hex")}`));
  const machineNonce = randomBytes32();
  const latest = await publicClient.getBlock();
  const auth = {
    pullId,
    player: player.account.address,
    machineId,
    machineNonce,
    configVersion: 1n,
    priceIdr: 10_000n,
    deadline: latest.timestamp + 600n,
  };
  const playerSignature = await player.signTypedData({
    domain,
    types: pullAuthorizationTypes,
    primaryType: "PullAuthorization",
    message: auth,
  });
  const backendSignature = await backendSigner.signTypedData({
    domain,
    types: pullAuthorizationTypes,
    primaryType: "PullAuthorization",
    message: auth,
  });

  const started = performance.now();
  const requestHash = await gacha.write.requestDraw([auth, playerSignature, backendSignature], {
    account: relayer.account,
  });
  const requestReceipt = await publicClient.waitForTransactionReceipt({ hash: requestHash });
  const pending = await gacha.read.getDraw([pullId]);
  if (pending.status !== 1) throw new Error(`Hybrid sample ${trial} did not reach PENDING.`);

  const randomWord = BigInt(randomBytes32());
  const fulfillHash = await coordinator.write.fulfillRandomWordsWithOverride(
    [pending.vrfRequestId, gacha.address, [randomWord]],
  );
  const fulfillReceipt = await publicClient.waitForTransactionReceipt({ hash: fulfillHash });
  const fulfilled = await gacha.read.getDraw([pullId]);
  const preview = await gacha.read.previewPrizeForRandomWord([fulfilled.configVersion, fulfilled.randomWord]);
  if (fulfilled.status !== 2 || fulfilled.prizeId !== preview) {
    throw new Error(`Hybrid sample ${trial} failed fulfillment/preview verification.`);
  }

  const measurement: Measurement = {
    trial,
    latency_ms: Number((performance.now() - started).toFixed(3)),
    transaction_gas: [Number(requestReceipt.gasUsed), Number(fulfillReceipt.gasUsed)],
    total_gas: Number(requestReceipt.gasUsed + fulfillReceipt.gasUsed),
  };
  if (save) hybridMeasurements.push(measurement);
}

console.log(`Running ${WARMUP} warm-up and ${SAMPLES} measured paired trials on a local OP EVM.`);
for (let i = 0; i < WARMUP + SAMPLES; i += 1) {
  const save = i >= WARMUP;
  const trial = i - WARMUP + 1;
  if (i % 2 === 0) {
    await measureCommitReveal(i + 1, save);
    await measureHybrid(i + 1, save);
  } else {
    await measureHybrid(i + 1, save);
    await measureCommitReveal(i + 1, save);
  }
  if (save && (trial % 10 === 0 || trial === SAMPLES)) {
    console.log(`Completed paired measured trials: ${trial}/${SAMPLES}`);
  }
}

const result = {
  experiment: "local_op_evm_architecture_reference_benchmark",
  generated_at: new Date().toISOString(),
  chain_id: chainId,
  network: "Hardhat hardhatOp simulated EVM",
  software_revision: process.env.GITHUB_SHA ?? null,
  warmup_trials_per_architecture: WARMUP,
  measured_trials_per_architecture: SAMPLES,
  shared_parameters: {
    prize_weights: [70, 25, 5],
    prize_ids: prizeIds,
    pull_price_idr: 10000,
    prize_mapping: "randomWord modulo total weight followed by cumulative weights",
  },
  database_only: {
    status: "measured_by_separate_php_mysql_runner",
    results_file: "../backend/storage/app/architecture-db-only-results.json",
    timing_boundary: "Laravel WalletLedgerService reservation plus CSPRNG prize mapping and benchmark audit insert in one MySQL transaction",
    note: "Database-only uses MySQL and is not run on the EVM; compare its application/DB latency separately from local EVM measurements.",
  },
  commit_reveal: {
    trust_model: "server commitment before player seed contribution; server later reveals seed; committer can still withhold reveal until deadline",
    timing_boundary: "commit transaction submission to confirmed reveal transaction and state verification",
    latency_ms: summarize(commitMeasurements.map(x => x.latency_ms)),
    total_gas_units: summarize(commitMeasurements.map(x => x.total_gas)),
    transactions_per_draw: 3,
    samples: commitMeasurements,
  },
  hybrid_vrf_reference: {
    trust_model: "dual EIP-712 authorization followed by contract requestDraw and local VRF coordinator mock fulfillment",
    timing_boundary: "requestDraw transaction submission to mock fulfillment confirmation and deterministic preview verification",
    latency_ms: summarize(hybridMeasurements.map(x => x.latency_ms)),
    total_gas_units: summarize(hybridMeasurements.map(x => x.total_gas)),
    transactions_per_draw: 2,
    samples: hybridMeasurements,
  },
  limitations: [
    "This is a reproducible local simulated-EVM benchmark, not a Base Sepolia or production measurement.",
    "The Chainlink VRF coordinator is a local mock; no live randomness, subscription billing, RPC latency, or testnet fee is measured.",
    "The commit-reveal contract is a minimal research reference, not a complete production system; it has a reveal-withholding liveness risk and no fiat wallet/dispensing implementation.",
    "Database-only latency is measured separately on MySQL; it is an application/database metric and must not be combined with EVM timings into one undifferentiated latency claim.",
    "Gas units on the local simulator are not Rupiah cost estimates.",
    "The three designs have different trust assumptions; this benchmark compares measured execution work, not equivalent security guarantees.",
  ],
};
writeFileSync(OUTPUT, JSON.stringify(result, null, 2));
console.log(JSON.stringify({
  output: OUTPUT,
  warmup: WARMUP,
  samples: SAMPLES,
  commit_reveal: { latency_ms: result.commit_reveal.latency_ms, total_gas_units: result.commit_reveal.total_gas_units },
  hybrid_vrf_reference: { latency_ms: result.hybrid_vrf_reference.latency_ms, total_gas_units: result.hybrid_vrf_reference.total_gas_units },
  note: "Database-only measurement is saved by the PHP MySQL runner as a separate linked evidence file.",
}, null, 2));
