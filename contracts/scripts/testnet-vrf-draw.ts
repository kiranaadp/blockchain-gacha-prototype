import { randomBytes } from "node:crypto";
import { keccak256, stringToHex } from "viem";
import { generatePrivateKey, privateKeyToAccount } from "viem/accounts";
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

function requireEnv(name: string): string {
  const value = process.env[name]?.trim();
  if (!value) {
    throw new Error(`Missing required environment variable: ${name}`);
  }
  return value;
}

function sleep(ms: number) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

const contractAddress = requireEnv("GACHA_CONTRACT_ADDRESS") as `0x${string}`;
const machineCode = process.env.INITIAL_MACHINE_CODE?.trim() || "GACHA-001";
const timeoutMs = Number(process.env.VRF_POLL_TIMEOUT_MS || "180000");

const { viem } = await network.create();
const publicClient = await viem.getPublicClient();
const [relayer, fallbackPlayer] = await viem.getWalletClients();

const backendSignerAccount = process.env.BACKEND_SIGNER_KEY?.trim()
  ? privateKeyToAccount(process.env.BACKEND_SIGNER_KEY.trim() as `0x${string}`)
  : null;
const playerAccount = process.env.TEST_PLAYER_PRIVATE_KEY?.trim()
  ? privateKeyToAccount(process.env.TEST_PLAYER_PRIVATE_KEY.trim() as `0x${string}`)
  : (fallbackPlayer ? null : privateKeyToAccount(generatePrivateKey()));

const gacha = await viem.getContractAt("GachaAuditDraw", contractAddress);
const chainId = await publicClient.getChainId();
const activeConfigVersion = await gacha.read.activeConfigVersion();
if (activeConfigVersion === 0n) {
  throw new Error("No active config version on GachaAuditDraw. Run vrf:setup first.");
}

const machineId = keccak256(stringToHex(machineCode));
if (!(await gacha.read.isMachineActive([machineId]))) {
  throw new Error(`Machine ${machineCode} is not active.`);
}

const latestBlock = await publicClient.getBlock();
const pullId = `0x${randomBytes(32).toString("hex")}` as `0x${string}`;
const machineNonce = `0x${randomBytes(32).toString("hex")}` as `0x${string}`;
const playerAddr = playerAccount
  ? playerAccount.address
  : (fallbackPlayer?.account.address ?? relayer.account.address);

const auth = {
  pullId,
  player: playerAddr,
  machineId,
  machineNonce,
  configVersion: activeConfigVersion,
  priceIdr: 10_000n,
  deadline: latestBlock.timestamp + 600n,
};

const domain = {
  name: "GachaAuditDraw",
  version: "1",
  chainId,
  verifyingContract: gacha.address,
} as const;

const playerSig = playerAccount
  ? await playerAccount.signTypedData({
      domain,
      types: PULL_AUTHORIZATION_TYPES,
      primaryType: "PullAuthorization",
      message: auth,
    })
  : await (fallbackPlayer ?? relayer).signTypedData({
      domain,
      types: PULL_AUTHORIZATION_TYPES,
      primaryType: "PullAuthorization",
      message: auth,
    });

const backendSig = backendSignerAccount
  ? await backendSignerAccount.signTypedData({
      domain,
      types: PULL_AUTHORIZATION_TYPES,
      primaryType: "PullAuthorization",
      message: auth,
    })
  : await relayer.signTypedData({
      domain,
      types: PULL_AUTHORIZATION_TYPES,
      primaryType: "PullAuthorization",
      message: auth,
    });

console.log("=== Testnet Chainlink VRF v2.5 Draw Test ===");
console.log("Chain ID       :", chainId);
console.log("Contract       :", gacha.address);
console.log("Pull ID        :", pullId);
console.log("Machine Code   :", machineCode);
console.log("Config Version :", activeConfigVersion.toString());

const t0 = Date.now();
const reqTxHash = await gacha.write.requestDraw([auth, playerSig, backendSig], {
  account: relayer.account,
});
const reqReceipt = await publicClient.waitForTransactionReceipt({ hash: reqTxHash });
const pendingDraw = await gacha.read.getDraw([pullId]);

console.log("Request Tx     :", reqTxHash);
console.log("Request Block  :", reqReceipt.blockNumber.toString());
console.log("Gas Used       :", reqReceipt.gasUsed.toString());
console.log("Eff. Gas Price :", reqReceipt.effectiveGasPrice.toString());
console.log("VRF Request ID :", pendingDraw.vrfRequestId.toString());
console.log("Waiting for Chainlink VRF v2.5 fulfillment...");

const deadlineTs = Date.now() + timeoutMs;
while (Date.now() < deadlineTs) {
  const current = await gacha.read.getDraw([pullId]);
  if (current.status === 2) {
    const latencyMs = Date.now() - t0;
    const expectedPrize = await gacha.read.previewPrizeForRandomWord([
      current.configVersion,
      current.randomWord,
    ]);
    const events = await publicClient.getContractEvents({
      address: gacha.address,
      abi: gacha.abi,
      eventName: "DrawFulfilled",
      args: { pullId },
      fromBlock: reqReceipt.blockNumber,
      strict: true,
    });
    const fulfillmentEvent = events[0];
    console.log("FULFILLED!");
    console.log("Fulfill Tx     :", fulfillmentEvent?.transactionHash ?? "unknown");
    console.log("Fulfill Block  :", fulfillmentEvent?.blockNumber?.toString() ?? "unknown");
    console.log("Random Word    :", current.randomWord.toString());
    console.log("Prize ID       :", current.prizeId);
    console.log("Re-verify Match:", expectedPrize === current.prizeId);
    console.log("Latency (ms)   :", latencyMs);
    process.exit(0);
  }
  if (current.status === 3) {
    throw new Error("Draw was cancelled before fulfillment.");
  }
  await sleep(3000);
}

throw new Error(
  `Timed out after ${timeoutMs}ms waiting for VRF fulfillment (requestId=${pendingDraw.vrfRequestId}).`,
);
