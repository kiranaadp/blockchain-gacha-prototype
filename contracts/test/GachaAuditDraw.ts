import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { keccak256, stringToHex } from "viem";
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

describe("GachaAuditDraw", async function () {
  const { viem, networkHelpers } = await network.create();
  const publicClient = await viem.getPublicClient();
  const [
    admin,
    proposer,
    executor,
    machineAdmin,
    relayer,
    backendSigner,
    operator,
    refundAttestor,
    player,
  ] = await viem.getWalletClients();

  const MACHINE_ID = keccak256(stringToHex("GACHA-001"));
  const PRIZE_COMMON = keccak256(stringToHex("PRIZE_COMMON"));
  const PRIZE_RARE = keccak256(stringToHex("PRIZE_RARE"));
  const PRIZE_SSR = keccak256(stringToHex("PRIZE_SSR"));
  const MANIFEST_HASH = keccak256(
    stringToHex('{"version":1,"prizes":["COMMON","RARE","SSR"]}'),
  );

  async function deployGachaFixture() {
    const coordinator = await viem.deployContract("LocalVRFCoordinatorV2_5Mock", [
      10n ** 15n,
      10n ** 9n,
      10n ** 15n,
    ]);

    const subHash = await coordinator.write.createSubscription();
    await publicClient.waitForTransactionReceipt({ hash: subHash });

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

    await gacha.write.grantRole([
      await gacha.read.CONFIG_PROPOSER_ROLE(),
      proposer.account.address,
    ]);
    await gacha.write.grantRole([
      await gacha.read.CONFIG_EXECUTOR_ROLE(),
      executor.account.address,
    ]);
    await gacha.write.grantRole([
      await gacha.read.MACHINE_ADMIN_ROLE(),
      machineAdmin.account.address,
    ]);
    await gacha.write.grantRole([
      await gacha.read.DRAW_RELAYER_ROLE(),
      relayer.account.address,
    ]);
    await gacha.write.grantRole([
      await gacha.read.BACKEND_SIGNER_ROLE(),
      backendSigner.account.address,
    ]);
    await gacha.write.grantRole([
      await gacha.read.OPERATOR_ROLE(),
      operator.account.address,
    ]);
    await gacha.write.grantRole([
      await gacha.read.REFUND_ATTESTOR_ROLE(),
      refundAttestor.account.address,
    ]);

    await gacha.write.proposeConfig(
      [1n, [PRIZE_COMMON, PRIZE_RARE, PRIZE_SSR], [70, 25, 5], MANIFEST_HASH, "ipfs://v1"],
      { account: proposer.account },
    );
    await gacha.write.activateConfig([1n], { account: executor.account });
    await gacha.write.registerMachine([MACHINE_ID], {
      account: machineAdmin.account,
    });

    return { coordinator, gacha, subId };
  }

  it("Should verify EIP-712 signatures, fulfill VRF, and re-verify deterministic prize", async function () {
    const { coordinator, gacha } = await networkHelpers.loadFixture(
      deployGachaFixture,
    );

    const chainId = await publicClient.getChainId();
    const latestTs = await networkHelpers.time.latest();

    const auth = {
      pullId: keccak256(stringToHex("pull-viem-1")),
      player: player.account.address,
      machineId: MACHINE_ID,
      machineNonce: keccak256(stringToHex("nonce-viem-1")),
      configVersion: 1n,
      priceIdr: 10_000n,
      deadline: BigInt(latestTs + 300),
    };

    const domain = {
      name: "GachaAuditDraw",
      version: "1",
      chainId,
      verifyingContract: gacha.address,
    } as const;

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

    await viem.assertions.emit(
      gacha.write.requestDraw([auth, playerSig, backendSig], {
        account: relayer.account,
      }),
      gacha,
      "DrawRequested",
    );

    const drawBefore = await gacha.read.getDraw([auth.pullId]);
    assert.equal(drawBefore.status, 1); // PENDING

    // 97 % 100 = 97 -> cumulative weights: 70 (COMMON), 95 (RARE), 100 (SSR) => PRIZE_SSR
    await viem.assertions.emitWithArgs(
      coordinator.write.fulfillRandomWordsWithOverride([
        drawBefore.vrfRequestId,
        gacha.address,
        [97n],
      ]),
      gacha,
      "DrawFulfilled",
      [auth.pullId, drawBefore.vrfRequestId, 97n, PRIZE_SSR, 1n, drawBefore.configHash],
    );

    const drawAfter = await gacha.read.getDraw([auth.pullId]);
    assert.equal(drawAfter.status, 2); // FULFILLED
    assert.equal(drawAfter.prizeId, PRIZE_SSR);

    const recomputed = await gacha.read.previewPrizeForRandomWord([1n, 97n]);
    assert.equal(recomputed, PRIZE_SSR);
  });

  it("Should record refund once after physical dispense failure and reject duplicate refund", async function () {
    const { coordinator, gacha } = await networkHelpers.loadFixture(
      deployGachaFixture,
    );

    const chainId = await publicClient.getChainId();
    const latestTs = await networkHelpers.time.latest();

    const auth = {
      pullId: keccak256(stringToHex("pull-viem-refund")),
      player: player.account.address,
      machineId: MACHINE_ID,
      machineNonce: keccak256(stringToHex("nonce-viem-refund")),
      configVersion: 1n,
      priceIdr: 10_000n,
      deadline: BigInt(latestTs + 300),
    };

    const domain = {
      name: "GachaAuditDraw",
      version: "1",
      chainId,
      verifyingContract: gacha.address,
    } as const;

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

    await gacha.write.requestDraw([auth, playerSig, backendSig], {
      account: relayer.account,
    });

    const pending = await gacha.read.getDraw([auth.pullId]);
    await coordinator.write.fulfillRandomWordsWithOverride([
      pending.vrfRequestId,
      gacha.address,
      [10n],
    ]);

    const ledgerEntryHash = keccak256(stringToHex("ledger-refund-1"));
    const reasonHash = keccak256(stringToHex("ACTUATOR_JAM"));

    await viem.assertions.emitWithArgs(
      gacha.write.recordRefund([auth.pullId, 10_000n, ledgerEntryHash, reasonHash], {
        account: refundAttestor.account,
      }),
      gacha,
      "RefundRecorded",
      [auth.pullId, 10_000n, ledgerEntryHash, reasonHash],
    );

    await viem.assertions.revertWithCustomError(
      gacha.write.recordRefund([auth.pullId, 10_000n, ledgerEntryHash, reasonHash], {
        account: refundAttestor.account,
      }),
      gacha,
      "RefundAlreadyRecorded",
    );
  });
});
