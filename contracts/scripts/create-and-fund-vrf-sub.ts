import { encodeAbiParameters, formatEther, parseAbi, parseEther } from "viem";
import { network } from "hardhat";

const VRF_COORDINATOR_ABI = parseAbi([
  "function createSubscription() external returns (uint256 subId)",
  "function getSubscription(uint256 subId) external view returns (uint96 balance, uint96 nativeBalance, uint64 reqCount, address owner, address[] consumers)",
  "event SubscriptionCreated(uint256 indexed subId, address owner)",
]);

const LINK_TOKEN_ABI = parseAbi([
  "function balanceOf(address account) external view returns (uint256)",
  "function transferAndCall(address to, uint256 value, bytes data) external returns (bool)",
]);

const coordinatorAddress = (
  process.env.VRF_COORDINATOR?.trim() ||
  "0x5C210eF41CD1a72de73bF76eC39637bB0d3d7BEE"
) as `0x${string}`;

const linkTokenAddress = (
  process.env.BASE_SEPOLIA_LINK_TOKEN?.trim() ||
  "0xE4aB69C077896252FAFBD49EFD26B5D171A32410"
) as `0x${string}`;

const fundAmountLink = process.env.VRF_FUND_AMOUNT_LINK?.trim() || "5";

const { viem } = await network.create();
const publicClient = await viem.getPublicClient();
const [deployer] = await viem.getWalletClients();

const chainId = await publicClient.getChainId();
const ethBalance = await publicClient.getBalance({ address: deployer.account.address });
const linkBalance = await publicClient.readContract({
  address: linkTokenAddress,
  abi: LINK_TOKEN_ABI,
  functionName: "balanceOf",
  args: [deployer.account.address],
});

console.log("=== Create & Fund Chainlink VRF v2.5 Subscription ===");
console.log("Chain ID        :", chainId);
console.log("Account         :", deployer.account.address);
console.log("ETH Balance     :", formatEther(ethBalance), "ETH");
console.log("LINK Balance    :", formatEther(linkBalance), "LINK");
console.log("Coordinator     :", coordinatorAddress);

let subId = BigInt(process.env.VRF_SUBSCRIPTION_ID?.trim() || "0");

if (subId === 0n) {
  console.log("Creating new VRF v2.5 subscription...");
  const createTx = await deployer.writeContract({
    address: coordinatorAddress,
    abi: VRF_COORDINATOR_ABI,
    functionName: "createSubscription",
  });
  const receipt = await publicClient.waitForTransactionReceipt({ hash: createTx });
  console.log("createSubscription tx:", createTx);

  const events = await publicClient.getContractEvents({
    address: coordinatorAddress,
    abi: VRF_COORDINATOR_ABI,
    eventName: "SubscriptionCreated",
    fromBlock: receipt.blockNumber,
    toBlock: receipt.blockNumber,
    strict: true,
  });
  const created = events.find(
    (e) => e.transactionHash.toLowerCase() === createTx.toLowerCase(),
  );
  if (!created) {
    throw new Error("SubscriptionCreated event not found in receipt.");
  }
  subId = created.args.subId;
  console.log("Created Sub ID  :", subId.toString());
} else {
  console.log("Using existing Sub ID:", subId.toString());
}

const [currentLinkBal] = await publicClient.readContract({
  address: coordinatorAddress,
  abi: VRF_COORDINATOR_ABI,
  functionName: "getSubscription",
  args: [subId],
});

if (currentLinkBal === 0n) {
  const amountWei = parseEther(fundAmountLink);
  console.log(`Funding subscription with ${fundAmountLink} LINK...`);
  const encodedSubId = encodeAbiParameters([{ type: "uint256" }], [subId]);
  const fundTx = await deployer.writeContract({
    address: linkTokenAddress,
    abi: LINK_TOKEN_ABI,
    functionName: "transferAndCall",
    args: [coordinatorAddress, amountWei, encodedSubId],
  });
  await publicClient.waitForTransactionReceipt({ hash: fundTx });
  console.log("Funding tx      :", fundTx);
}

const [finalBal, finalNativeBal, reqCount, owner, consumers] =
  await publicClient.readContract({
    address: coordinatorAddress,
    abi: VRF_COORDINATOR_ABI,
    functionName: "getSubscription",
    args: [subId],
  });

console.log("Sub Owner       :", owner);
console.log("Sub LINK Balance:", formatEther(finalBal), "LINK");
console.log("Sub Native Bal  :", formatEther(finalNativeBal), "ETH");
console.log("Request Count   :", reqCount.toString());
console.log("Consumers       :", consumers.length);
console.log(`VRF_SUBSCRIPTION_ID=${subId.toString()}`);
