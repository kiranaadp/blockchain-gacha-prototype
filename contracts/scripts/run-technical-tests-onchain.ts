import {
  createPublicClient,
  http,
  keccak256,
  stringToHex,
  parseAbi,
} from "viem";
import { baseSepolia } from "viem/chains";
import { network } from "hardhat";

const PULL_AUTHORIZATION_TYPES = {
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

function percentile(values: number[], p: number): number {
  const sorted = [...values].sort((a, b) => a - b);
  const idx = Math.max(0, Math.min(sorted.length - 1, Math.ceil((p / 100) * sorted.length) - 1));
  return sorted[idx];
}

function selectPrizeOffchain(
  prizeIds: readonly `0x${string}`[],
  weights: readonly number[],
  randomWord: bigint,
): `0x${string}` {
  const totalWeight = weights.reduce((acc, w) => acc + BigInt(w), 0n);
  const r = randomWord % totalWeight;
  let cumulative = 0n;
  for (let i = 0; i < weights.length; i++) {
    cumulative += BigInt(weights[i]);
    if (cumulative > r) {
      return prizeIds[i];
    }
  }
  return prizeIds[prizeIds.length - 1];
}

const { viem, networkHelpers } = await network.create({
  network: "hardhatOp",
  chainType: "op",
});

const publicClient = await viem.getPublicClient();
const [admin, proposer, executor, machineAdmin, relayer, backendSigner, operator, refundAttestor, player] =
  await viem.getWalletClients();

const coordinator = await viem.deployContract("LocalVRFCoordinatorV2_5Mock", [
  10n ** 15n,
  10n ** 9n,
  10n ** 15n,
]);
const subTx = await coordinator.write.createSubscription();
await publicClient.waitForTransactionReceipt({ hash: subTx });
const subEvents = await publicClient.getContractEvents({
  address: coordinator.address,
  abi: coordinator.abi,
  eventName: "SubscriptionCreated",
  strict: true,
});
const subId = subEvents[0].args.subId;
await coordinator.write.fundSubscription([subId, 1000n * 10n ** 18n]);

const gacha = await viem.deployContract("GachaAuditDraw", [
  admin.account.address,
  coordinator.address,
  {
    keyHash: keccak256(stringToHex("BASE_SEPOLIA_KEY_HASH")),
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

await gacha.write.grantRole([await gacha.read.CONFIG_PROPOSER_ROLE(), proposer.account.address]);
await gacha.write.grantRole([await gacha.read.CONFIG_EXECUTOR_ROLE(), executor.account.address]);
await gacha.write.grantRole([await gacha.read.MACHINE_ADMIN_ROLE(), machineAdmin.account.address]);
await gacha.write.grantRole([await gacha.read.DRAW_RELAYER_ROLE(), relayer.account.address]);
await gacha.write.grantRole([await gacha.read.BACKEND_SIGNER_ROLE(), backendSigner.account.address]);
await gacha.write.grantRole([await gacha.read.OPERATOR_ROLE(), operator.account.address]);
await gacha.write.grantRole([await gacha.read.REFUND_ATTESTOR_ROLE(), refundAttestor.account.address]);

const MACHINE_ID = keccak256(stringToHex("GACHA-001"));
await gacha.write.registerMachine([MACHINE_ID], { account: machineAdmin.account });

const PRIZE_COMMON = keccak256(stringToHex("PRIZE_COMMON"));
const PRIZE_RARE = keccak256(stringToHex("PRIZE_RARE"));
const PRIZE_SSR = keccak256(stringToHex("PRIZE_SSR"));
const PRIZE_SECRET = keccak256(stringToHex("PRIZE_SECRET"));

const v1Prizes = [PRIZE_COMMON, PRIZE_RARE, PRIZE_SSR] as const;
const v1Weights = [70, 25, 5] as const;
const v2Prizes = [PRIZE_COMMON, PRIZE_RARE, PRIZE_SSR, PRIZE_SECRET] as const;
const v2Weights = [50, 30, 15, 5] as const;

await gacha.write.proposeConfig(
  [1n, [...v1Prizes], [...v1Weights], keccak256(stringToHex('{"v":1}')), "ipfs://v1"],
  { account: proposer.account },
);
await gacha.write.activateConfig([1n], { account: executor.account });

const chainId = await publicClient.getChainId();
const domain = {
  name: "GachaAuditDraw",
  version: "1",
  chainId,
  verifyingContract: gacha.address,
} as const;

// ============================================================================
// TEST 6: Draw result re-verification (100 draws across v1 & v2 on hardhatOp)
// ============================================================================
const totalSamples = 100;
let matchedCount = 0;
const requestGasSamples: number[] = [];
const fulfillGasSamples: number[] = [];

for (let i = 0; i < totalSamples; i++) {
  if (i === 50) {
    await gacha.write.proposeConfig(
      [2n, [...v2Prizes], [...v2Weights], keccak256(stringToHex('{"v":2}')), "ipfs://v2"],
      { account: proposer.account },
    );
    await gacha.write.activateConfig([2n], { account: executor.account });
  }

  const activeVer = i < 50 ? 1n : 2n;
  const prizes = i < 50 ? v1Prizes : v2Prizes;
  const weights = i < 50 ? v1Weights : v2Weights;

  const latestTs = await networkHelpers.time.latest();
  const auth = {
    pullId: keccak256(stringToHex(`reverify-pull-${i}`)),
    player: player.account.address,
    machineId: MACHINE_ID,
    machineNonce: keccak256(stringToHex(`reverify-nonce-${i}`)),
    configVersion: activeVer,
    priceIdr: 10_000n,
    deadline: BigInt(latestTs + 600),
  };

  const playerSig = await player.signTypedData({
    domain,
    types: PULL_AUTHORIZATION_TYPES,
    primaryType: "PullAuthorization",
    message: auth,
  });
  const backendSig = await backendSigner.signTypedData({
    domain,
    types: PULL_AUTHORIZATION_TYPES,
    primaryType: "PullAuthorization",
    message: auth,
  });

  const reqTx = await gacha.write.requestDraw([auth, playerSig, backendSig], {
    account: relayer.account,
  });
  const reqReceipt = await publicClient.waitForTransactionReceipt({ hash: reqTx });
  requestGasSamples.push(Number(reqReceipt.gasUsed));

  const pending = await gacha.read.getDraw([auth.pullId]);
  const randomWord = BigInt(keccak256(stringToHex(`vrf-seed-${i}`)));
  const fulTx = await coordinator.write.fulfillRandomWordsWithOverride([
    pending.vrfRequestId,
    gacha.address,
    [randomWord],
  ]);
  const fulReceipt = await publicClient.waitForTransactionReceipt({ hash: fulTx });
  fulfillGasSamples.push(Number(fulReceipt.gasUsed));

  const draw = await gacha.read.getDraw([auth.pullId]);
  const cfg = await gacha.read.getConfig([draw.configVersion]);
  const offchainPrize = selectPrizeOffchain(prizes, weights, draw.randomWord);
  const onchainPreview = await gacha.read.previewPrizeForRandomWord([
    draw.configVersion,
    draw.randomWord,
  ]);

  if (
    draw.prizeId === offchainPrize &&
    draw.prizeId === onchainPreview &&
    draw.configHash === cfg.configHash
  ) {
    matchedCount++;
  }
}

// ============================================================================
// TEST 3 (On-chain): Duplicate refund (1st succeeds, 30 retries revert)
// ============================================================================
const refundPullId = keccak256(stringToHex("reverify-pull-0"));
const ledgerEntryHash = keccak256(stringToHex("ledger-entry-0"));
const reasonHash = keccak256(stringToHex("DISPENSE_FAILED"));
const refundDeployBlock = await publicClient.getBlockNumber();

await gacha.write.recordRefund(
  [refundPullId, 10_000n, ledgerEntryHash, reasonHash],
  { account: refundAttestor.account },
);

let duplicateRefundReverts = 0;
for (let r = 0; r < 30; r++) {
  try {
    await gacha.write.recordRefund(
      [refundPullId, 10_000n, ledgerEntryHash, reasonHash],
      { account: refundAttestor.account },
    );
  } catch {
    duplicateRefundReverts++;
  }
}

const refundEvents = await publicClient.getContractEvents({
  address: gacha.address,
  abi: gacha.abi,
  eventName: "RefundRecorded",
  fromBlock: refundDeployBlock,
  strict: true,
});

// ============================================================================
// Live Base Sepolia Draw Re-verification (from our deployed contract)
// ============================================================================
const liveClient = createPublicClient({
  chain: baseSepolia,
  transport: http(process.env.BASE_SEPOLIA_RPC_URL || "https://sepolia.base.org"),
});
const LIVE_CONTRACT = "0xD7EDBA1B5a89B9567C8978932F2B790991Bc98e8";
const LIVE_PULL_ID =
  "0xd64f0ee352576199ceb6c8c647067306c9d3cd84b68550c4580ff4b90064f8d7";

const liveAbi = parseAbi([
  "function getDraw(bytes32 pullId) external view returns ((bytes32 pullId, address player, bytes32 machineId, uint64 configVersion, bytes32 configHash, uint256 priceIdr, uint256 vrfRequestId, uint256 randomWord, bytes32 prizeId, uint64 requestedAt, uint64 fulfilledAt, uint8 status))",
  "function getConfig(uint64 version) external view returns ((uint64 configVersion, bytes32 configHash, bytes32 manifestHash, string manifestURI, uint256 totalWeight, bytes32[] prizeIds, uint32[] weights, uint64 proposedAt, uint64 activatedAt, bool exists))",
  "function previewPrizeForRandomWord(uint64 configVersion, uint256 randomWord) external view returns (bytes32)",
]);

const liveDraw = await liveClient.readContract({
  address: LIVE_CONTRACT,
  abi: liveAbi,
  functionName: "getDraw",
  args: [LIVE_PULL_ID],
});
const liveCfg = await liveClient.readContract({
  address: LIVE_CONTRACT,
  abi: liveAbi,
  functionName: "getConfig",
  args: [liveDraw.configVersion],
});
const liveOffchainPrize = selectPrizeOffchain(
  liveCfg.prizeIds,
  liveCfg.weights,
  liveDraw.randomWord,
);
const livePreviewPrize = await liveClient.readContract({
  address: LIVE_CONTRACT,
  abi: liveAbi,
  functionName: "previewPrizeForRandomWord",
  args: [liveDraw.configVersion, liveDraw.randomWord],
});

console.log(
  JSON.stringify(
    {
      test_3_duplicate_refund_onchain: {
        duplicate_attempts: 30,
        reverted_attempts: duplicateRefundReverts,
        refund_recorded_events: refundEvents.length,
        passed: duplicateRefundReverts === 30 && refundEvents.length === 1,
      },
      test_6_draw_reverification_local: {
        samples: totalSamples,
        matched: matchedCount,
        match_rate_pct: (matchedCount / totalSamples) * 100,
        request_gas_median: percentile(requestGasSamples, 50),
        request_gas_p95: percentile(requestGasSamples, 95),
        fulfill_gas_median: percentile(fulfillGasSamples, 50),
        fulfill_gas_p95: percentile(fulfillGasSamples, 95),
        passed: matchedCount === totalSamples,
      },
      test_6_live_base_sepolia_reverification: {
        contract: LIVE_CONTRACT,
        pull_id: LIVE_PULL_ID,
        config_version: Number(liveDraw.configVersion),
        config_hash_match: liveDraw.configHash === liveCfg.configHash,
        prize_match:
          liveDraw.prizeId === liveOffchainPrize &&
          liveDraw.prizeId === livePreviewPrize,
        random_word: liveDraw.randomWord.toString(),
        prize_id: liveDraw.prizeId,
      },
    },
    null,
    2,
  ),
);
