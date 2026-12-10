import fs from "node:fs";
import path from "node:path";
import { encodeFunctionData, keccak256, parseAbi, stringToHex, zeroHash } from "viem";
import { privateKeyToAccount } from "viem/accounts";
import { network } from "hardhat";

const VRF_COORDINATOR_ABI = parseAbi([
  "function getSubscription(uint256 subId) external view returns (uint96 balance, uint96 nativeBalance, uint64 reqCount, address owner, address[] consumers)",
  "function addConsumer(uint256 subId, address consumer) external",
]);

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

function resolveTimelockAddress(chainId: number): `0x${string}` | "" {
  const fromEnv = process.env.TIMELOCK_CONTRACT_ADDRESS?.trim();
  if (fromEnv) {
    return fromEnv as `0x${string}`;
  }

  for (const dirName of [`chain-${chainId}-timelock`, `chain-${chainId}`]) {
    const deployedPath = path.resolve(
      process.cwd(),
      "ignition",
      "deployments",
      dirName,
      "deployed_addresses.json",
    );
    if (fs.existsSync(deployedPath)) {
      const json = JSON.parse(fs.readFileSync(deployedPath, "utf8")) as Record<string, string>;
      if (json["GachaAuditDrawModule#GachaTimelockController"]) {
        return json["GachaAuditDrawModule#GachaTimelockController"] as `0x${string}`;
      }
    }
  }

  return "";
}

const contractAddress = requireEnv("GACHA_CONTRACT_ADDRESS") as `0x${string}`;
const subId = BigInt(requireEnv("VRF_SUBSCRIPTION_ID"));
const machineCode = process.env.INITIAL_MACHINE_CODE?.trim() || "GACHA-001";
const backendSignerKey = process.env.BACKEND_SIGNER_KEY?.trim() || "";
const backendSignerAddress = (
  process.env.BACKEND_SIGNER_ADDRESS?.trim() ||
  (backendSignerKey ? privateKeyToAccount(backendSignerKey as `0x${string}`).address : "")
) as `0x${string}` | "";
const relayerAddress = (process.env.DRAW_RELAYER_ADDRESS?.trim() || "") as `0x${string}` | "";

const { viem } = await network.create();
const publicClient = await viem.getPublicClient();
const [deployer] = await viem.getWalletClients();

const chainId = await publicClient.getChainId();
const gacha = await viem.getContractAt("GachaAuditDraw", contractAddress);
const coordinatorAddress = await gacha.read.s_vrfCoordinator();
const timelockAddress = resolveTimelockAddress(chainId);

console.log("=== Chainlink VRF v2.5 Setup & Verification ===");
console.log("Chain ID           :", chainId);
console.log("Caller             :", deployer.account.address);
console.log("GachaAuditDraw     :", gacha.address);
console.log("TimelockController :", timelockAddress || "(none / direct admin)");
console.log("VRF Coordinator    :", coordinatorAddress);
console.log("Subscription ID    :", subId.toString());

const [balance, nativeBalance, reqCount, subOwner, consumers] =
  await publicClient.readContract({
    address: coordinatorAddress,
    abi: VRF_COORDINATOR_ABI,
    functionName: "getSubscription",
    args: [subId],
  });

console.log("Sub Owner          :", subOwner);
console.log("Sub LINK Balance   :", balance.toString(), "juels");
console.log("Sub Native Balance :", nativeBalance.toString(), "wei");
console.log("Sub Request Count  :", reqCount.toString());

const isConsumer = consumers.some(
  (addr) => addr.toLowerCase() === gacha.address.toLowerCase(),
);
console.log("Consumer Registered:", isConsumer);

if (!isConsumer) {
  if (subOwner.toLowerCase() === deployer.account.address.toLowerCase()) {
    console.log("Adding GachaAuditDraw as VRF consumer...");
    const addTx = await deployer.writeContract({
      address: coordinatorAddress,
      abi: VRF_COORDINATOR_ABI,
      functionName: "addConsumer",
      args: [subId, gacha.address],
    });
    await publicClient.waitForTransactionReceipt({ hash: addTx });
    console.log("Consumer added in tx:", addTx);
  } else {
    console.log(
      `ACTION REQUIRED: ${deployer.account.address} is not the subscription owner (${subOwner}). Add ${gacha.address} as a consumer at https://vrf.chain.link/`,
    );
  }
}

const defaultAdminRole = await gacha.read.DEFAULT_ADMIN_ROLE();
const isDirectAdmin = await gacha.read.hasRole([defaultAdminRole, deployer.account.address]);
const isTimelockAdmin = timelockAddress
  ? await gacha.read.hasRole([defaultAdminRole, timelockAddress])
  : false;

const roleTargets: Array<{ name: string; role: `0x${string}`; addr: `0x${string}` }> = [
  {
    name: "CONFIG_PROPOSER_ROLE",
    role: await gacha.read.CONFIG_PROPOSER_ROLE(),
    addr: deployer.account.address,
  },
  {
    name: "MACHINE_ADMIN_ROLE",
    role: await gacha.read.MACHINE_ADMIN_ROLE(),
    addr: deployer.account.address,
  },
  {
    name: "OPERATOR_ROLE",
    role: await gacha.read.OPERATOR_ROLE(),
    addr: deployer.account.address,
  },
  {
    name: "REFUND_ATTESTOR_ROLE",
    role: await gacha.read.REFUND_ATTESTOR_ROLE(),
    addr: deployer.account.address,
  },
  {
    name: "PAUSER_ROLE",
    role: await gacha.read.PAUSER_ROLE(),
    addr: deployer.account.address,
  },
  {
    name: "DRAW_RELAYER_ROLE",
    role: await gacha.read.DRAW_RELAYER_ROLE(),
    addr: relayerAddress || deployer.account.address,
  },
  {
    name: "BACKEND_SIGNER_ROLE",
    role: await gacha.read.BACKEND_SIGNER_ROLE(),
    addr: backendSignerAddress || deployer.account.address,
  },
];

if (isTimelockAdmin && timelockAddress) {
  const timelock = await viem.getContractAt("GachaTimelockController", timelockAddress);
  const timelockDelay = await timelock.read.getMinDelay();
  const minActivationDelay = await gacha.read.minActivationDelay();
  console.log("Timelock Min Delay :", timelockDelay.toString(), "sec");
  console.log("Min ActivationDelay:", minActivationDelay.toString(), "sec");

  const missingRoles: Array<{ name: string; role: `0x${string}`; addr: `0x${string}` }> = [];
  for (const item of roleTargets) {
    if (!(await gacha.read.hasRole([item.role, item.addr]))) {
      missingRoles.push(item);
    }
  }

  if (missingRoles.length > 0) {
    const targets = missingRoles.map(() => gacha.address);
    const values = missingRoles.map(() => 0n);
    const payloads = missingRoles.map((item) =>
      encodeFunctionData({
        abi: gacha.abi,
        functionName: "grantRole",
        args: [item.role, item.addr],
      }),
    );
    const salt = keccak256(
      stringToHex(`vrf-setup-roles:${gacha.address}:${missingRoles.map((r) => `${r.name}:${r.addr}`).join(",")}`),
    );
    const batchId = await timelock.read.hashOperationBatch([targets, values, payloads, zeroHash, salt]);

    if (!(await timelock.read.isOperation([batchId]))) {
      const schedTx = await timelock.write.scheduleBatch([
        targets,
        values,
        payloads,
        zeroHash,
        salt,
        timelockDelay,
      ]);
      await publicClient.waitForTransactionReceipt({ hash: schedTx });
      console.log("Timelock scheduleBatch(roles) tx:", schedTx);
    }

    while (!(await timelock.read.isOperationReady([batchId]))) {
      const ts = await timelock.read.getTimestamp([batchId]);
      const latest = await publicClient.getBlock();
      const remaining = Number(ts > latest.timestamp ? ts - latest.timestamp : 0n);
      console.log(`Waiting for roles timelock readiness (${remaining}s remaining)...`);
      await sleep(Math.min(Math.max(remaining, 3), 15) * 1000);
    }

    const execTx = await timelock.write.executeBatch([targets, values, payloads, zeroHash, salt]);
    await publicClient.waitForTransactionReceipt({ hash: execTx });
    console.log("Timelock executeBatch(roles) tx :", execTx);
    for (const item of missingRoles) {
      console.log(`Granted via Timelock ${item.name} -> ${item.addr}`);
    }
  }

  const machineId = keccak256(stringToHex(machineCode));
  if (!(await gacha.read.isMachineActive([machineId]))) {
    const tx = await gacha.write.registerMachine([machineId]);
    await publicClient.waitForTransactionReceipt({ hash: tx });
    console.log(`Registered machine ${machineCode} (${machineId}) tx:`, tx);
  }

  if ((await gacha.read.activeConfigVersion()) === 0n) {
    let cfg1 = await gacha.read.getConfig([1n]);
    if (!cfg1.exists) {
      const manifestCanonical = JSON.stringify({
        version: 1,
        currency: "IDR",
        price_idr: 10000,
        prizes: [
          { id: "PRIZE_COMMON", weight: 70 },
          { id: "PRIZE_RARE", weight: 25 },
          { id: "PRIZE_SSR", weight: 5 },
        ],
      });
      const manifestHash = keccak256(stringToHex(manifestCanonical));
      const prizeIds = [
        keccak256(stringToHex("PRIZE_COMMON")),
        keccak256(stringToHex("PRIZE_RARE")),
        keccak256(stringToHex("PRIZE_SSR")),
      ];
      const weights = [70, 25, 5];

      const proposeTx = await gacha.write.proposeConfig([
        1n,
        prizeIds,
        weights,
        manifestHash,
        "https://example.invalid/gacha/manifest-v1.json",
      ]);
      await publicClient.waitForTransactionReceipt({ hash: proposeTx });
      console.log("Proposed config v1 tx:", proposeTx);
      cfg1 = await gacha.read.getConfig([1n]);
    }

    try {
      await publicClient.simulateContract({
        address: gacha.address,
        abi: gacha.abi,
        functionName: "activateConfig",
        args: [1n],
        account: deployer.account,
      });
      throw new Error("Expected direct activateConfig to revert under Timelock governance");
    } catch (err: unknown) {
      const msg = err instanceof Error ? err.message : String(err);
      if (msg.includes("Expected direct activateConfig to revert")) {
        throw err;
      }
      console.log("Verified: direct activateConfig() reverted (Timelock required).");
    }

    const activateCalldata = encodeFunctionData({
      abi: gacha.abi,
      functionName: "activateConfig",
      args: [1n],
    });
    const activateSalt = keccak256(stringToHex(`vrf-setup-activate-v1:${gacha.address}`));
    const activateOpId = await timelock.read.hashOperation([
      gacha.address,
      0n,
      activateCalldata,
      zeroHash,
      activateSalt,
    ]);

    const requiredDelay = timelockDelay > minActivationDelay ? timelockDelay : minActivationDelay;
    if (!(await timelock.read.isOperation([activateOpId]))) {
      const schedActivateTx = await timelock.write.schedule([
        gacha.address,
        0n,
        activateCalldata,
        zeroHash,
        activateSalt,
        requiredDelay,
      ]);
      await publicClient.waitForTransactionReceipt({ hash: schedActivateTx });
      console.log("Timelock schedule(activateConfig v1) tx:", schedActivateTx);
    }

    while (true) {
      const ready = await timelock.read.isOperationReady([activateOpId]);
      const latest = await publicClient.getBlock();
      const activationUnlockAt = cfg1.proposedAt + minActivationDelay;
      if (ready && latest.timestamp >= activationUnlockAt) {
        break;
      }
      const ts = await timelock.read.getTimestamp([activateOpId]);
      const targetTs = ts > activationUnlockAt ? ts : activationUnlockAt;
      const remaining = Number(targetTs > latest.timestamp ? targetTs - latest.timestamp : 0n);
      console.log(`Waiting for activateConfig timelock readiness (${remaining}s remaining)...`);
      await sleep(Math.min(Math.max(remaining, 3), 15) * 1000);
    }

    const execActivateTx = await timelock.write.execute([
      gacha.address,
      0n,
      activateCalldata,
      zeroHash,
      activateSalt,
    ]);
    await publicClient.waitForTransactionReceipt({ hash: execActivateTx });
    console.log("Timelock execute(activateConfig v1) tx :", execActivateTx);
  }
} else if (isDirectAdmin) {
  roleTargets.push({
    name: "CONFIG_EXECUTOR_ROLE",
    role: await gacha.read.CONFIG_EXECUTOR_ROLE(),
    addr: deployer.account.address,
  });

  for (const item of roleTargets) {
    if (!(await gacha.read.hasRole([item.role, item.addr]))) {
      const tx = await gacha.write.grantRole([item.role, item.addr]);
      await publicClient.waitForTransactionReceipt({ hash: tx });
      console.log(`Granted ${item.name} -> ${item.addr}`);
    }
  }

  const machineId = keccak256(stringToHex(machineCode));
  if (!(await gacha.read.isMachineActive([machineId]))) {
    const tx = await gacha.write.registerMachine([machineId]);
    await publicClient.waitForTransactionReceipt({ hash: tx });
    console.log(`Registered machine ${machineCode} (${machineId})`);
  }

  if ((await gacha.read.activeConfigVersion()) === 0n) {
    const manifestCanonical = JSON.stringify({
      version: 1,
      currency: "IDR",
      price_idr: 10000,
      prizes: [
        { id: "PRIZE_COMMON", weight: 70 },
        { id: "PRIZE_RARE", weight: 25 },
        { id: "PRIZE_SSR", weight: 5 },
      ],
    });
    const manifestHash = keccak256(stringToHex(manifestCanonical));
    const prizeIds = [
      keccak256(stringToHex("PRIZE_COMMON")),
      keccak256(stringToHex("PRIZE_RARE")),
      keccak256(stringToHex("PRIZE_SSR")),
    ];
    const weights = [70, 25, 5];

    const proposeTx = await gacha.write.proposeConfig([
      1n,
      prizeIds,
      weights,
      manifestHash,
      "https://example.invalid/gacha/manifest-v1.json",
    ]);
    await publicClient.waitForTransactionReceipt({ hash: proposeTx });

    const minActivationDelay = await gacha.read.minActivationDelay();
    if (minActivationDelay > 0n) {
      const cfg1 = await gacha.read.getConfig([1n]);
      while (true) {
        const latest = await publicClient.getBlock();
        if (latest.timestamp >= cfg1.proposedAt + minActivationDelay) {
          break;
        }
        await sleep(5000);
      }
    }

    const activateTx = await gacha.write.activateConfig([1n]);
    await publicClient.waitForTransactionReceipt({ hash: activateTx });
    console.log("Proposed & activated config version 1");
  }
}

console.log("Active Config Version:", (await gacha.read.activeConfigVersion()).toString());
console.log("Setup verification complete.");
