import { encodeAbiParameters, keccak256, parseAbiParameters, stringToHex } from "viem";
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

function computeConfigHash(
  version: bigint,
  prizeIds: readonly `0x${string}`[],
  weights: readonly number[],
  manifestHash: `0x${string}`,
): `0x${string}` {
  return keccak256(
    encodeAbiParameters(
      parseAbiParameters("uint64, bytes32[], uint32[], bytes32"),
      [version, prizeIds, weights, manifestHash],
    ),
  );
}

const { viem, networkHelpers } = await network.create({
  network: "hardhatOp",
  chainType: "op",
});

const publicClient = await viem.getPublicClient();
const [admin, proposer, executor, machineAdmin, relayer, backendSigner, player] =
  await viem.getWalletClients();

console.log("=== Uji Konfigurasi Hadiah & Versioning di Local Blockchain (hardhatOp) ===");
console.log("Chain ID:", await publicClient.getChainId());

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
await coordinator.write.fundSubscription([subId, 100n * 10n ** 18n]);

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

const machineId = keccak256(stringToHex("GACHA-001"));
await gacha.write.registerMachine([machineId], { account: machineAdmin.account });

const PRIZE_COMMON = keccak256(stringToHex("PRIZE_COMMON"));
const PRIZE_RARE = keccak256(stringToHex("PRIZE_RARE"));
const PRIZE_SSR = keccak256(stringToHex("PRIZE_SSR"));
const PRIZE_SECRET = keccak256(stringToHex("PRIZE_SECRET"));

const prizeLabelById = new Map<string, string>([
  [PRIZE_COMMON, "PRIZE_COMMON"],
  [PRIZE_RARE, "PRIZE_RARE"],
  [PRIZE_SSR, "PRIZE_SSR"],
  [PRIZE_SECRET, "PRIZE_SECRET"],
]);

// --- Version 1 ---
const v1Manifest = JSON.stringify({
  version: 1,
  prizes: [
    { id: "PRIZE_COMMON", weight: 70 },
    { id: "PRIZE_RARE", weight: 25 },
    { id: "PRIZE_SSR", weight: 5 },
  ],
});
const v1ManifestHash = keccak256(stringToHex(v1Manifest));
const v1Prizes = [PRIZE_COMMON, PRIZE_RARE, PRIZE_SSR] as const;
const v1Weights = [70, 25, 5] as const;
const v1ExpectedHash = computeConfigHash(1n, v1Prizes, v1Weights, v1ManifestHash);

const proposeV1Tx = await gacha.write.proposeConfig(
  [1n, [...v1Prizes], [...v1Weights], v1ManifestHash, "ipfs://gacha-v1"],
  { account: proposer.account },
);
const proposeV1Receipt = await publicClient.waitForTransactionReceipt({ hash: proposeV1Tx });
const activateV1Tx = await gacha.write.activateConfig([1n], { account: executor.account });
const activateV1Receipt = await publicClient.waitForTransactionReceipt({ hash: activateV1Tx });

const v1OnChain = await gacha.read.getConfig([1n]);
console.log("\n[Config v1]");
console.log("  proposeConfig tx  :", proposeV1Tx, `(gasUsed=${proposeV1Receipt.gasUsed})`);
console.log("  activateConfig tx :", activateV1Tx, `(gasUsed=${activateV1Receipt.gasUsed})`);
console.log("  off-chain hash    :", v1ExpectedHash);
console.log("  on-chain hash     :", v1OnChain.configHash);
console.log("  hash match        :", v1ExpectedHash === v1OnChain.configHash);
console.log("  activeVersion     :", await gacha.read.activeConfigVersion());

// --- Draw on Version 1 ---
const chainId = await publicClient.getChainId();
const domain = {
  name: "GachaAuditDraw",
  version: "1",
  chainId,
  verifyingContract: gacha.address,
} as const;

async function runDraw(label: string, configVersion: bigint, randomWord: bigint) {
  const latestTs = await networkHelpers.time.latest();
  const auth = {
    pullId: keccak256(stringToHex(`pull-${label}`)),
    player: player.account.address,
    machineId,
    machineNonce: keccak256(stringToHex(`nonce-${label}`)),
    configVersion,
    priceIdr: 10_000n,
    deadline: BigInt(latestTs + 300),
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
  await publicClient.waitForTransactionReceipt({ hash: reqTx });

  const pending = await gacha.read.getDraw([auth.pullId]);
  const fulTx = await coordinator.write.fulfillRandomWordsWithOverride([
    pending.vrfRequestId,
    gacha.address,
    [randomWord],
  ]);
  await publicClient.waitForTransactionReceipt({ hash: fulTx });

  return await gacha.read.getDraw([auth.pullId]);
}

const drawV1 = await runDraw("local-v1", 1n, 96n);
console.log("\n[Draw on v1 with randomWord=96]");
console.log("  prizeId           :", prizeLabelById.get(drawV1.prizeId) ?? drawV1.prizeId);
console.log("  configHash        :", drawV1.configHash);

// --- Version 2 ---
const v2Manifest = JSON.stringify({
  version: 2,
  prizes: [
    { id: "PRIZE_COMMON", weight: 50 },
    { id: "PRIZE_RARE", weight: 30 },
    { id: "PRIZE_SSR", weight: 15 },
    { id: "PRIZE_SECRET", weight: 5 },
  ],
});
const v2ManifestHash = keccak256(stringToHex(v2Manifest));
const v2Prizes = [PRIZE_COMMON, PRIZE_RARE, PRIZE_SSR, PRIZE_SECRET] as const;
const v2Weights = [50, 30, 15, 5] as const;
const v2ExpectedHash = computeConfigHash(2n, v2Prizes, v2Weights, v2ManifestHash);

const proposeV2Tx = await gacha.write.proposeConfig(
  [2n, [...v2Prizes], [...v2Weights], v2ManifestHash, "ipfs://gacha-v2"],
  { account: proposer.account },
);
await publicClient.waitForTransactionReceipt({ hash: proposeV2Tx });
console.log("\n[Config v2 proposed (not yet activated)]");
console.log("  activeVersion     :", await gacha.read.activeConfigVersion());

const activateV2Tx = await gacha.write.activateConfig([2n], { account: executor.account });
await publicClient.waitForTransactionReceipt({ hash: activateV2Tx });
const v2OnChain = await gacha.read.getConfig([2n]);
console.log("\n[Config v2 activated]");
console.log("  off-chain hash    :", v2ExpectedHash);
console.log("  on-chain hash     :", v2OnChain.configHash);
console.log("  hash match        :", v2ExpectedHash === v2OnChain.configHash);
console.log("  activeVersion     :", await gacha.read.activeConfigVersion());

const drawV2 = await runDraw("local-v2", 2n, 96n);
console.log("\n[Draw on v2 with randomWord=96]");
console.log("  prizeId           :", prizeLabelById.get(drawV2.prizeId) ?? drawV2.prizeId);
console.log("  configHash        :", drawV2.configHash);

const reverifyV1 = await gacha.read.previewPrizeForRandomWord([1n, 96n]);
const reverifyV2 = await gacha.read.previewPrizeForRandomWord([2n, 96n]);
console.log("\n[Historical Re-verification]");
console.log("  v1(randomWord=96) :", prizeLabelById.get(reverifyV1));
console.log("  v2(randomWord=96) :", prizeLabelById.get(reverifyV2));
