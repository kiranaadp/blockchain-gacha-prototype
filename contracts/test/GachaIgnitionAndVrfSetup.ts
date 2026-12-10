import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { encodeFunctionData, keccak256, stringToHex, zeroHash } from "viem";
import { network } from "hardhat";
import GachaAuditDrawModule from "../ignition/modules/GachaAuditDraw.js";

describe("GachaAuditDraw Ignition & VRF v2.5 Deployment Module", async function () {
  const { viem, ignition, networkHelpers, publicClient } = await (async () => {
    const conn = await network.create({
      network: "hardhatOp",
      chainType: "op",
    });
    const publicClient = await conn.viem.getPublicClient();
    return { ...conn, publicClient };
  })();

  it("Should deploy GachaTimelockController + GachaAuditDraw via Ignition and enforce Timelock governance", async function () {
    const [deployer] = await viem.getWalletClients();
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

    const keyHash =
      "0x9e1344a1247c8a1785d0a4681a27152bffdb43666ae5bf7d14d24a5efd44bf71" as const;

    const { timelock, gachaAuditDraw } = await ignition.deploy(GachaAuditDrawModule, {
      parameters: {
        GachaAuditDrawModule: {
          governanceProposer: deployer.account.address,
          governanceExecutor: deployer.account.address,
          vrfCoordinator: coordinator.address,
          keyHash,
          subId,
          requestConfirmations: 3,
          callbackGasLimit: 250_000,
          numWords: 1,
          nativePayment: false,
          minCancelDelay: 300n,
          minActivationDelay: 300n,
          timelockMinDelay: 300n,
        },
      },
    });

    await coordinator.write.addConsumer([subId, gachaAuditDraw.address]);

    assert.equal(await gachaAuditDraw.read.minCancelDelay(), 300n);
    assert.equal(await gachaAuditDraw.read.minActivationDelay(), 300n);
    assert.equal(await timelock.read.getMinDelay(), 300n);

    // Verify governance handover: Timelock holds CONFIG_EXECUTOR_ROLE and DEFAULT_ADMIN_ROLE; deployer does not
    const execRole = await gachaAuditDraw.read.CONFIG_EXECUTOR_ROLE();
    const adminRole = await gachaAuditDraw.read.DEFAULT_ADMIN_ROLE();
    assert.equal(await gachaAuditDraw.read.hasRole([execRole, timelock.address]), true);
    assert.equal(await gachaAuditDraw.read.hasRole([execRole, deployer.account.address]), false);
    assert.equal(await gachaAuditDraw.read.hasRole([adminRole, timelock.address]), true);
    assert.equal(await gachaAuditDraw.read.hasRole([adminRole, deployer.account.address]), false);

    // Grant MACHINE_ADMIN_ROLE via TimelockController
    const machineRole = await gachaAuditDraw.read.MACHINE_ADMIN_ROLE();
    const grantCalldata = encodeFunctionData({
      abi: gachaAuditDraw.abi,
      functionName: "grantRole",
      args: [machineRole, deployer.account.address],
    });
    const salt = keccak256(stringToHex("ignition-grant-machine-admin"));
    await timelock.write.schedule([
      gachaAuditDraw.address,
      0n,
      grantCalldata,
      zeroHash,
      salt,
      300n,
    ]);
    await networkHelpers.time.increase(300);
    await timelock.write.execute([
      gachaAuditDraw.address,
      0n,
      grantCalldata,
      zeroHash,
      salt,
    ]);

    const machineId = keccak256(stringToHex("GACHA-001"));
    await gachaAuditDraw.write.registerMachine([machineId]);
    assert.equal(await gachaAuditDraw.read.isMachineActive([machineId]), true);
  });
});
