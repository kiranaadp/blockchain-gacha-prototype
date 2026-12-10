import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import path from "node:path";
import { describe, it } from "node:test";
import { encodeFunctionData, keccak256, stringToHex, zeroHash } from "viem";
import { network } from "hardhat";

function runRelayerSignAuth(payload: Record<string, unknown>) {
  const scriptPath = path.resolve(process.cwd(), "scripts/relayer-cli.mjs");
  const stdout = execFileSync(process.execPath, [scriptPath, "sign-auth"], {
    input: JSON.stringify(payload),
    encoding: "utf8",
  });
  return JSON.parse(stdout.trim());
}

describe("Relayer CLI Bridge -> GachaAuditDraw Dual-Signature Compatibility", async function () {
  const { viem, networkHelpers } = await network.create({
    network: "hardhatOp",
    chainType: "op",
  });
  const publicClient = await viem.getPublicClient();
  const [admin, proposer, multisigProposer, multisigExecutor, machineAdmin, relayer] =
    await viem.getWalletClients();

  // Standard Hardhat test private keys for local bridge compatibility testing
  const PLAYER_PK =
    "0x59c6995e998f97a5a0044966f0945389dc9e86dae88c7a8412f4603b6b78690d";
  const PLAYER_ADDR = "0x70997970C51812dc3A010C7d01b50e0d17dc79C8";
  const BACKEND_PK =
    "0x5de4111afa1a4b94908f83103eb1f1706367c2e68ca870fc3fb9a804cdab365a";
  const BACKEND_ADDR = "0x3C44CdDdB6a900fa2b585dd299e03d12FA4293BC";

  it("Should execute requestDraw on-chain using dual signatures produced by relayer-cli.mjs", async function () {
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
      60n,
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
      60n,
    ]);
    await coordinator.write.addConsumer([subId, gacha.address]);

    await gacha.write.grantRole([await gacha.read.CONFIG_PROPOSER_ROLE(), proposer.account.address]);
    await gacha.write.grantRole([await gacha.read.CONFIG_EXECUTOR_ROLE(), timelock.address]);
    await gacha.write.grantRole([await gacha.read.MACHINE_ADMIN_ROLE(), machineAdmin.account.address]);
    await gacha.write.grantRole([await gacha.read.DRAW_RELAYER_ROLE(), relayer.account.address]);
    await gacha.write.grantRole([await gacha.read.BACKEND_SIGNER_ROLE(), BACKEND_ADDR]);

    await gacha.write.registerMachine([keccak256(stringToHex("GACHA-001"))], {
      account: machineAdmin.account,
    });
    await gacha.write.proposeConfig(
      [1n, [keccak256(stringToHex("PRIZE_COMMON"))], [100], keccak256(stringToHex('{"v":1}')), "ipfs://v1"],
      { account: proposer.account },
    );

    const calldata = encodeFunctionData({
      abi: gacha.abi,
      functionName: "activateConfig",
      args: [1n],
    });
    const salt = keccak256(stringToHex("bridge-activate"));
    await timelock.write.schedule([gacha.address, 0n, calldata, zeroHash, salt, 60n], {
      account: multisigProposer.account,
    });
    await networkHelpers.time.increase(60);
    await timelock.write.execute([gacha.address, 0n, calldata, zeroHash, salt], {
      account: multisigExecutor.account,
    });

    const chainId = await publicClient.getChainId();
    const latestTs = await networkHelpers.time.latest();

    const authForBridge = {
      pullId: keccak256(stringToHex("bridge-e2e-pull")),
      player: PLAYER_ADDR,
      machineId: "GACHA-001",
      machineNonce: keccak256(stringToHex("bridge-e2e-nonce")),
      configVersion: 1,
      priceIdr: 10000,
      deadline: latestTs + 600,
    };

    // 1. Player signs typed data
    const playerSigned = runRelayerSignAuth({
      chainId,
      contractAddress: gacha.address,
      auth: authForBridge,
      backendSignerKey: PLAYER_PK,
    });

    // 2. relayer-cli.mjs verifies player signature and produces backend attestation signature
    const backendSigned = runRelayerSignAuth({
      chainId,
      contractAddress: gacha.address,
      auth: authForBridge,
      playerSignature: playerSigned.backend_signature,
      backendSignerKey: BACKEND_PK,
    });

    assert.equal(backendSigned.player_signature_valid, true);
    assert.equal(
      backendSigned.machine_id_bytes32,
      keccak256(stringToHex("GACHA-001")),
    );

    // 3. Submit both signatures straight to GachaAuditDraw.requestDraw()
    await viem.assertions.emit(
      gacha.write.requestDraw(
        [
          {
            pullId: authForBridge.pullId,
            player: PLAYER_ADDR,
            machineId: backendSigned.machine_id_bytes32,
            machineNonce: authForBridge.machineNonce,
            configVersion: 1n,
            priceIdr: 10000n,
            deadline: BigInt(authForBridge.deadline),
          },
          playerSigned.backend_signature,
          backendSigned.backend_signature,
        ],
        { account: relayer.account },
      ),
      gacha,
      "DrawRequested",
    );
  });
});
