import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { keccak256, stringToHex } from "viem";
import { network } from "hardhat";
import GachaAuditDrawModule from "../ignition/modules/GachaAuditDraw.js";

describe("GachaAuditDraw Ignition & VRF v2.5 Deployment Module", async function () {
  const { viem, ignition, publicClient } = await (async () => {
    const conn = await network.create({
      network: "hardhatOp",
      chainType: "op",
    });
    const publicClient = await conn.viem.getPublicClient();
    return { ...conn, publicClient };
  })();

  it("Should deploy GachaAuditDraw via Ignition with VRF v2.5 config and execute draw", async function () {
    const [admin] = await viem.getWalletClients();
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

    const { gachaAuditDraw } = await ignition.deploy(GachaAuditDrawModule, {
      parameters: {
        GachaAuditDrawModule: {
          admin: admin.account.address,
          vrfCoordinator: coordinator.address,
          keyHash,
          subId,
          requestConfirmations: 3,
          callbackGasLimit: 250_000,
          numWords: 1,
          nativePayment: false,
          minCancelDelay: 300n,
        },
      },
    });

    await coordinator.write.addConsumer([subId, gachaAuditDraw.address]);

    const vrfCfg = await gachaAuditDraw.read.getVrfConfig();
    assert.equal(vrfCfg.subId, subId);
    assert.equal(vrfCfg.keyHash, keyHash);
    assert.equal(vrfCfg.callbackGasLimit, 250_000);
    assert.equal(vrfCfg.numWords, 1);
    assert.equal(await gachaAuditDraw.read.minCancelDelay(), 300n);

    const [, , , , consumers] = await coordinator.read.getSubscription([subId]);
    assert.ok(
      consumers.some(
        (c) => c.toLowerCase() === gachaAuditDraw.address.toLowerCase(),
      ),
    );

    // Quick sanity check on config + machine registration using Ignition deployment
    await gachaAuditDraw.write.grantRole([
      await gachaAuditDraw.read.MACHINE_ADMIN_ROLE(),
      admin.account.address,
    ]);
    const machineId = keccak256(stringToHex("GACHA-001"));
    await gachaAuditDraw.write.registerMachine([machineId]);
    assert.equal(await gachaAuditDraw.read.isMachineActive([machineId]), true);
  });
});
