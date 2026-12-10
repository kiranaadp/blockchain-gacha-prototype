import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  encodeAbiParameters,
  encodeFunctionData,
  keccak256,
  parseAbiParameters,
  stringToHex,
  zeroHash,
} from "viem";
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

const TIMELOCK_DELAY = 300n;

function computeOffchainConfigHash(
  version: bigint,
  prizeIds: readonly `0x${string}`[],
  weights: readonly number[],
  manifestHash: `0x${string}`,
): `0x${string}` {
  const encoded = encodeAbiParameters(
    parseAbiParameters("uint64, bytes32[], uint32[], bytes32"),
    [version, prizeIds, weights, manifestHash],
  );
  return keccak256(encoded);
}

describe("Prize Configuration, Versioning & Timelock (Local OP Blockchain)", async function () {
  const { viem, networkHelpers } = await network.create({
    network: "hardhatOp",
    chainType: "op",
  });
  const publicClient = await viem.getPublicClient();
  const [
    admin,
    proposer,
    multisigProposer,
    multisigExecutor,
    machineAdmin,
    relayer,
    backendSigner,
    player,
    outsider,
  ] = await viem.getWalletClients();

  const MACHINE_ID = keccak256(stringToHex("GACHA-001"));
  const PRIZE_COMMON = keccak256(stringToHex("PRIZE_COMMON"));
  const PRIZE_RARE = keccak256(stringToHex("PRIZE_RARE"));
  const PRIZE_SSR = keccak256(stringToHex("PRIZE_SSR"));
  const PRIZE_SECRET = keccak256(stringToHex("PRIZE_SECRET"));

  async function deployBaseFixture() {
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

    const timelock = await viem.deployContract("GachaTimelockController", [
      TIMELOCK_DELAY,
      [multisigProposer.account.address],
      [multisigExecutor.account.address],
      "0x0000000000000000000000000000000000000000",
    ]);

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
      TIMELOCK_DELAY,
    ]);

    await coordinator.write.addConsumer([subId, gacha.address]);
    await gacha.write.grantRole([
      await gacha.read.CONFIG_PROPOSER_ROLE(),
      proposer.account.address,
    ]);
    await gacha.write.grantRole([
      await gacha.read.CONFIG_EXECUTOR_ROLE(),
      timelock.address,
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
    await gacha.write.registerMachine([MACHINE_ID], {
      account: machineAdmin.account,
    });

    return { coordinator, gacha, timelock };
  }

  async function scheduleAndExecuteActivation(
    timelock: Awaited<ReturnType<typeof deployBaseFixture>>["timelock"],
    gacha: Awaited<ReturnType<typeof deployBaseFixture>>["gacha"],
    version: bigint,
    saltLabel: string,
  ) {
    const calldata = encodeFunctionData({
      abi: gacha.abi,
      functionName: "activateConfig",
      args: [version],
    });
    const salt = keccak256(stringToHex(saltLabel));

    await timelock.write.schedule(
      [gacha.address, 0n, calldata, zeroHash, salt, TIMELOCK_DELAY],
      { account: multisigProposer.account },
    );

    // Must revert if executed before timelock delay elapses
    await viem.assertions.revertWithCustomError(
      timelock.write.execute([gacha.address, 0n, calldata, zeroHash, salt], {
        account: multisigExecutor.account,
      }),
      timelock,
      "TimelockUnexpectedOperationState",
    );

    await networkHelpers.time.increase(Number(TIMELOCK_DELAY));

    await timelock.write.execute(
      [gacha.address, 0n, calldata, zeroHash, salt],
      { account: multisigExecutor.account },
    );
  }

  async function signAndRequestDraw(
    gacha: Awaited<ReturnType<typeof deployBaseFixture>>["gacha"],
    label: string,
    configVersion: bigint,
  ) {
    const chainId = await publicClient.getChainId();
    const latestTs = await networkHelpers.time.latest();

    const auth = {
      pullId: keccak256(stringToHex(`pull-${label}`)),
      player: player.account.address,
      machineId: MACHINE_ID,
      machineNonce: keccak256(stringToHex(`nonce-${label}`)),
      configVersion,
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

    return {
      auth,
      txPromise: gacha.write.requestDraw([auth, playerSig, backendSig], {
        account: relayer.account,
      }),
    };
  }

  it("Should compute deterministic configHash matching off-chain canonical manifest", async function () {
    const { gacha } = await networkHelpers.loadFixture(deployBaseFixture);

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
    const prizeIds = [PRIZE_COMMON, PRIZE_RARE, PRIZE_SSR] as const;
    const weights = [70, 25, 5] as const;
    const expectedConfigHash = computeOffchainConfigHash(
      1n,
      prizeIds,
      weights,
      manifestHash,
    );

    await viem.assertions.emitWithArgs(
      gacha.write.proposeConfig(
        [1n, [...prizeIds], [...weights], manifestHash, "ipfs://gacha-v1"],
        { account: proposer.account },
      ),
      gacha,
      "ConfigProposed",
      [1n, expectedConfigHash, manifestHash, proposer.account.address],
    );

    const onChainCfg = await gacha.read.getConfig([1n]);
    assert.equal(onChainCfg.configVersion, 1n);
    assert.equal(onChainCfg.configHash, expectedConfigHash);
    assert.equal(onChainCfg.manifestHash, manifestHash);
    assert.equal(onChainCfg.totalWeight, 100n);
    assert.deepEqual(onChainCfg.prizeIds, [...prizeIds]);
    assert.deepEqual(onChainCfg.weights, [...weights]);
    assert.equal(await gacha.read.activeConfigVersion(), 0n);
  });

  it("Should enforce TimelockController delay, version lifecycle, and historical auditability", async function () {
    const { coordinator, gacha, timelock } =
      await networkHelpers.loadFixture(deployBaseFixture);

    const v1ManifestHash = keccak256(stringToHex('{"version":1}'));
    const v1Prizes = [PRIZE_COMMON, PRIZE_RARE, PRIZE_SSR] as const;
    const v1Weights = [70, 25, 5] as const;
    const v1ConfigHash = computeOffchainConfigHash(
      1n,
      v1Prizes,
      v1Weights,
      v1ManifestHash,
    );

    await gacha.write.proposeConfig(
      [1n, [...v1Prizes], [...v1Weights], v1ManifestHash, "ipfs://v1"],
      { account: proposer.account },
    );

    // Direct EOA activation blocked
    await viem.assertions.revertWithCustomError(
      gacha.write.activateConfig([1n], { account: multisigExecutor.account }),
      gacha,
      "AccessControlUnauthorizedAccount",
    );

    // Proposed config v1 cannot be used before activation
    const preActivate = await signAndRequestDraw(gacha, "pre-activate", 1n);
    await viem.assertions.revertWithCustomErrorWithArgs(
      preActivate.txPromise,
      gacha,
      "ConfigNotActive",
      [1n, 0n],
    );

    // Activate v1 via TimelockController after delay
    await scheduleAndExecuteActivation(timelock, gacha, 1n, "activate-v1");
    assert.equal(await gacha.read.activeConfigVersion(), 1n);

    // Propose v2 while v1 stays active
    const v2ManifestHash = keccak256(stringToHex('{"version":2}'));
    const v2Prizes = [PRIZE_COMMON, PRIZE_RARE, PRIZE_SSR, PRIZE_SECRET] as const;
    const v2Weights = [50, 30, 15, 5] as const;
    const v2ConfigHash = computeOffchainConfigHash(
      2n,
      v2Prizes,
      v2Weights,
      v2ManifestHash,
    );

    await gacha.write.proposeConfig(
      [2n, [...v2Prizes], [...v2Weights], v2ManifestHash, "ipfs://v2"],
      { account: proposer.account },
    );
    assert.equal(await gacha.read.activeConfigVersion(), 1n);

    // Using v2 before timelocked activation fails
    const v2Early = await signAndRequestDraw(gacha, "v2-early", 2n);
    await viem.assertions.revertWithCustomErrorWithArgs(
      v2Early.txPromise,
      gacha,
      "ConfigNotActive",
      [2n, 1n],
    );

    // Draw using v1 succeeds while v2 waits in timelock
    const v1DrawReq = await signAndRequestDraw(gacha, "v1-active", 1n);
    await v1DrawReq.txPromise;
    const v1Pending = await gacha.read.getDraw([v1DrawReq.auth.pullId]);
    await coordinator.write.fulfillRandomWordsWithOverride([
      v1Pending.vrfRequestId,
      gacha.address,
      [96n],
    ]);

    const v1Fulfilled = await gacha.read.getDraw([v1DrawReq.auth.pullId]);
    assert.equal(v1Fulfilled.configVersion, 1n);
    assert.equal(v1Fulfilled.configHash, v1ConfigHash);
    assert.equal(v1Fulfilled.prizeId, PRIZE_SSR);

    // Activate v2 via TimelockController after delay
    await scheduleAndExecuteActivation(timelock, gacha, 2n, "activate-v2");
    assert.equal(await gacha.read.activeConfigVersion(), 2n);

    // Stale v1 authorization fails
    const v1Stale = await signAndRequestDraw(gacha, "v1-stale", 1n);
    await viem.assertions.revertWithCustomErrorWithArgs(
      v1Stale.txPromise,
      gacha,
      "ConfigNotActive",
      [1n, 2n],
    );

    // Draw using v2 succeeds
    const v2DrawReq = await signAndRequestDraw(gacha, "v2-active", 2n);
    await v2DrawReq.txPromise;
    const v2Pending = await gacha.read.getDraw([v2DrawReq.auth.pullId]);
    await coordinator.write.fulfillRandomWordsWithOverride([
      v2Pending.vrfRequestId,
      gacha.address,
      [96n],
    ]);

    const v2Fulfilled = await gacha.read.getDraw([v2DrawReq.auth.pullId]);
    assert.equal(v2Fulfilled.configVersion, 2n);
    assert.equal(v2Fulfilled.configHash, v2ConfigHash);
    assert.equal(v2Fulfilled.prizeId, PRIZE_SECRET);

    assert.equal(await gacha.read.previewPrizeForRandomWord([1n, 96n]), PRIZE_SSR);
    assert.equal(await gacha.read.previewPrizeForRandomWord([2n, 96n]), PRIZE_SECRET);
  });

  it("Should reject invalid config proposals, premature activations, and unauthorized callers", async function () {
    const { gacha, timelock } = await networkHelpers.loadFixture(deployBaseFixture);
    const manifestHash = keccak256(stringToHex('{"version":1}'));

    await viem.assertions.revertWithCustomError(
      gacha.write.proposeConfig(
        [0n, [PRIZE_COMMON], [100], manifestHash, "ipfs://v0"],
        { account: proposer.account },
      ),
      gacha,
      "InvalidConfigVersion",
    );

    await viem.assertions.revertWithCustomError(
      gacha.write.proposeConfig([1n, [], [], manifestHash, "ipfs://empty"], {
        account: proposer.account,
      }),
      gacha,
      "EmptyPrizeArray",
    );

    await viem.assertions.revertWithCustomError(
      gacha.write.proposeConfig(
        [1n, [PRIZE_COMMON, PRIZE_RARE], [100], manifestHash, "ipfs://mismatch"],
        { account: proposer.account },
      ),
      gacha,
      "ArrayLengthMismatch",
    );

    await viem.assertions.revertWithCustomError(
      gacha.write.proposeConfig(
        [1n, [zeroHash], [100], manifestHash, "ipfs://zero-prize"],
        { account: proposer.account },
      ),
      gacha,
      "InvalidPrizeId",
    );

    await viem.assertions.revertWithCustomError(
      gacha.write.proposeConfig(
        [1n, [PRIZE_COMMON], [0], manifestHash, "ipfs://zero-weight"],
        { account: proposer.account },
      ),
      gacha,
      "ZeroWeight",
    );

    await viem.assertions.revertWithCustomError(
      gacha.write.proposeConfig(
        [1n, [PRIZE_COMMON], [100], zeroHash, "ipfs://zero-manifest"],
        { account: proposer.account },
      ),
      gacha,
      "ZeroManifestHash",
    );

    await viem.assertions.revertWithCustomError(
      gacha.write.proposeConfig(
        [1n, [PRIZE_COMMON], [100], manifestHash, "ipfs://unauth"],
        { account: outsider.account },
      ),
      gacha,
      "AccessControlUnauthorizedAccount",
    );

    await gacha.write.proposeConfig(
      [1n, [PRIZE_COMMON], [100], manifestHash, "ipfs://v1"],
      { account: proposer.account },
    );

    await viem.assertions.revertWithCustomErrorWithArgs(
      gacha.write.proposeConfig(
        [1n, [PRIZE_RARE], [100], manifestHash, "ipfs://v1-edit"],
        { account: proposer.account },
      ),
      gacha,
      "ConfigAlreadyExists",
      [1n],
    );

    await viem.assertions.revertWithCustomError(
      gacha.write.activateConfig([1n], { account: outsider.account }),
      gacha,
      "AccessControlUnauthorizedAccount",
    );

    await scheduleAndExecuteActivation(timelock, gacha, 1n, "activate-v1-check");

    // Re-activating currently active version via timelock fails
    const reactivateData = encodeFunctionData({
      abi: gacha.abi,
      functionName: "activateConfig",
      args: [1n],
    });
    const salt2 = keccak256(stringToHex("reactivate-v1"));
    await timelock.write.schedule(
      [gacha.address, 0n, reactivateData, zeroHash, salt2, TIMELOCK_DELAY],
      { account: multisigProposer.account },
    );
    await networkHelpers.time.increase(Number(TIMELOCK_DELAY));
    await viem.assertions.revertWithCustomErrorWithArgs(
      timelock.write.execute([gacha.address, 0n, reactivateData, zeroHash, salt2], {
        account: multisigExecutor.account,
      }),
      gacha,
      "ConfigAlreadyActive",
      [1n],
    );
  });
});
