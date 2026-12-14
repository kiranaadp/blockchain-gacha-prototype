import { keccak256, parseAbi, stringToHex } from "viem";
import { privateKeyToAccount } from "viem/accounts";
import { network } from "hardhat";

const required = (name: string): string => {
  const value = process.env[name]?.trim();
  if (!value) throw new Error(`Missing ${name}`);
  return value;
};

const contractAddress = required("GACHA_CONTRACT_ADDRESS") as `0x${string}`;
const subscriptionId = BigInt(required("VRF_SUBSCRIPTION_ID"));
const machineCode = process.env.INITIAL_MACHINE_CODE?.trim() || "GACHA-001";
const { viem } = await network.create();
const publicClient = await viem.getPublicClient();
const [relayer] = await viem.getWalletClients();
const chainId = await publicClient.getChainId();
if (chainId !== 84532) throw new Error(`Expected Base Sepolia 84532, got ${chainId}`);

const backendSigner = process.env.BACKEND_SIGNER_KEY?.trim()
  ? privateKeyToAccount(process.env.BACKEND_SIGNER_KEY.trim() as `0x${string}`)
  : relayer.account;
const gacha = await viem.getContractAt("GachaAuditDraw", contractAddress);
const config = await gacha.read.getVrfConfig();
if (config.subId !== subscriptionId) throw new Error("VRF_SUBSCRIPTION_ID does not match the contract VRF configuration.");
const activeVersion = await gacha.read.activeConfigVersion();
if (activeVersion === 0n) throw new Error("No active prize configuration.");
const machineId = keccak256(stringToHex(machineCode));
if (!(await gacha.read.isMachineActive([machineId]))) throw new Error(`Machine ${machineCode} is not active.`);

const drawRole = await gacha.read.DRAW_RELAYER_ROLE();
if (!(await gacha.read.hasRole([drawRole, relayer.account.address]))) {
  throw new Error(`Relayer ${relayer.account.address} lacks DRAW_RELAYER_ROLE.`);
}
const signerRole = await gacha.read.BACKEND_SIGNER_ROLE();
if (!(await gacha.read.hasRole([signerRole, backendSigner.address]))) {
  throw new Error(`Backend signer ${backendSigner.address} lacks BACKEND_SIGNER_ROLE.`);
}

const coordinator = await gacha.read.s_vrfCoordinator();
const coordinatorAbi = parseAbi([
  "function getSubscription(uint256 subId) external view returns (uint96 balance, uint96 nativeBalance, uint64 reqCount, address owner, address[] consumers)",
]);
const [linkBalance, nativeBalance, requestCount, owner, consumers] = await publicClient.readContract({
  address: coordinator,
  abi: coordinatorAbi,
  functionName: "getSubscription",
  args: [subscriptionId],
});
if (!consumers.some((address) => address.toLowerCase() === contractAddress.toLowerCase())) {
  throw new Error("GachaAuditDraw is not an authorized VRF subscription consumer.");
}
if (linkBalance === 0n && nativeBalance === 0n) {
  throw new Error("VRF subscription has no LINK or native balance.");
}

console.log(JSON.stringify({
  preflight: "passed",
  chain_id: chainId,
  contract: contractAddress,
  active_config_version: activeVersion.toString(),
  machine_code: machineCode,
  relayer: relayer.account.address,
  backend_signer: backendSigner.address,
  coordinator,
  subscription_id: subscriptionId.toString(),
  subscription_owner: owner,
  subscription_link_juels: linkBalance.toString(),
  subscription_native_wei: nativeBalance.toString(),
  subscription_request_count: requestCount.toString(),
  consumer_authorized: true,
}, null, 2));
