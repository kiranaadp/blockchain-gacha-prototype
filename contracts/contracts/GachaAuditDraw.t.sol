// SPDX-License-Identifier: MIT
pragma solidity ^0.8.24;

import {Test} from "forge-std/Test.sol";
import {VRFCoordinatorV2_5Mock} from "@chainlink/contracts/src/v0.8/vrf/mocks/VRFCoordinatorV2_5Mock.sol";
import {GachaAuditDraw} from "./GachaAuditDraw.sol";
import {GachaTimelockController} from "./governance/GachaTimelockController.sol";

contract GachaAuditDrawTest is Test {
    VRFCoordinatorV2_5Mock internal coordinator;
    GachaAuditDraw internal gacha;
    GachaTimelockController internal timelock;

    uint256 internal subId;

    uint256 internal constant PLAYER_PK = 0xA11CE;
    uint256 internal constant BACKEND_SIGNER_PK = 0xBACE01;
    uint256 internal constant ATTACKER_PK = 0xBAD01;

    uint64 internal constant ACTIVATION_DELAY = 300;

    address internal admin = address(this);
    address internal proposer = makeAddr("proposer");
    address internal multisigProposer = makeAddr("multisigProposer");
    address internal multisigExecutor = makeAddr("multisigExecutor");
    address internal machineAdmin = makeAddr("machineAdmin");
    address internal relayer = makeAddr("relayer");
    address internal operator = makeAddr("operator");
    address internal refundAttestor = makeAddr("refundAttestor");
    address internal pauser = makeAddr("pauser");
    address internal player;
    address internal backendSigner;

    bytes32 internal constant KEY_HASH = keccak256("BASE_SEPOLIA_KEY_HASH");
    bytes32 internal constant MACHINE_ID = keccak256("GACHA-001");
    bytes32 internal constant MANIFEST_HASH = keccak256('{"version":1,"prizes":["COMMON","RARE","SSR"]}');
    bytes32 internal constant PRIZE_COMMON = keccak256("PRIZE_COMMON");
    bytes32 internal constant PRIZE_RARE = keccak256("PRIZE_RARE");
    bytes32 internal constant PRIZE_SSR = keccak256("PRIZE_SSR");

    function setUp() public {
        player = vm.addr(PLAYER_PK);
        backendSigner = vm.addr(BACKEND_SIGNER_PK);

        coordinator = new VRFCoordinatorV2_5Mock(0.001 ether, 1 gwei, 1e15);
        subId = coordinator.createSubscription();
        coordinator.fundSubscription(subId, 100 ether);

        address[] memory tlProposers = new address[](1);
        tlProposers[0] = multisigProposer;
        address[] memory tlExecutors = new address[](1);
        tlExecutors[0] = multisigExecutor;
        timelock = new GachaTimelockController(ACTIVATION_DELAY, tlProposers, tlExecutors, address(0));

        GachaAuditDraw.VrfConfig memory vrfCfg = GachaAuditDraw.VrfConfig({
            keyHash: KEY_HASH,
            subId: subId,
            requestConfirmations: 3,
            callbackGasLimit: 250_000,
            numWords: 1,
            nativePayment: false
        });

        gacha = new GachaAuditDraw(admin, address(coordinator), vrfCfg, 60, ACTIVATION_DELAY);
        coordinator.addConsumer(subId, address(gacha));

        gacha.grantRole(gacha.CONFIG_PROPOSER_ROLE(), proposer);
        gacha.grantRole(gacha.CONFIG_EXECUTOR_ROLE(), address(timelock));
        gacha.grantRole(gacha.MACHINE_ADMIN_ROLE(), machineAdmin);
        gacha.grantRole(gacha.DRAW_RELAYER_ROLE(), relayer);
        gacha.grantRole(gacha.BACKEND_SIGNER_ROLE(), backendSigner);
        gacha.grantRole(gacha.OPERATOR_ROLE(), operator);
        gacha.grantRole(gacha.REFUND_ATTESTOR_ROLE(), refundAttestor);
        gacha.grantRole(gacha.PAUSER_ROLE(), pauser);

        _proposeAndActivateDefaultConfig();

        vm.prank(machineAdmin);
        gacha.registerMachine(MACHINE_ID);
    }

    function _proposeAndActivateDefaultConfig() internal {
        bytes32[] memory prizes = new bytes32[](3);
        prizes[0] = PRIZE_COMMON;
        prizes[1] = PRIZE_RARE;
        prizes[2] = PRIZE_SSR;

        uint32[] memory weights = new uint32[](3);
        weights[0] = 70;
        weights[1] = 25;
        weights[2] = 5;

        vm.prank(proposer);
        gacha.proposeConfig(1, prizes, weights, MANIFEST_HASH, "ipfs://manifest-v1");

        _scheduleAndExecuteActivation(1, keccak256("salt-v1"));
    }

    function _scheduleAndExecuteActivation(uint64 version, bytes32 salt) internal {
        bytes memory data = abi.encodeCall(GachaAuditDraw.activateConfig, (version));
        vm.prank(multisigProposer);
        timelock.schedule(address(gacha), 0, data, bytes32(0), salt, ACTIVATION_DELAY);

        vm.warp(block.timestamp + ACTIVATION_DELAY);

        vm.prank(multisigExecutor);
        timelock.execute(address(gacha), 0, data, bytes32(0), salt);
    }

    function _buildAuth(
        bytes32 pullId,
        bytes32 nonce,
        uint64 deadline
    ) internal view returns (GachaAuditDraw.PullAuthorization memory) {
        return GachaAuditDraw.PullAuthorization({
            pullId: pullId,
            player: player,
            machineId: MACHINE_ID,
            machineNonce: nonce,
            configVersion: 1,
            priceIdr: 10_000,
            deadline: deadline
        });
    }

    function _signDigest(uint256 pk, bytes32 digest) internal pure returns (bytes memory) {
        (uint8 v, bytes32 r, bytes32 s) = vm.sign(pk, digest);
        return abi.encodePacked(r, s, v);
    }

    function test_ConfigIsImmutableAfterProposal() public {
        bytes32[] memory prizes = new bytes32[](1);
        prizes[0] = PRIZE_COMMON;
        uint32[] memory weights = new uint32[](1);
        weights[0] = 100;

        vm.prank(proposer);
        vm.expectRevert(abi.encodeWithSelector(GachaAuditDraw.ConfigAlreadyExists.selector, uint64(1)));
        gacha.proposeConfig(1, prizes, weights, MANIFEST_HASH, "ipfs://overwrite");

        GachaAuditDraw.Config memory cfg = gacha.getConfig(1);
        assertEq(cfg.configVersion, 1);
        assertEq(cfg.totalWeight, 100);
        assertEq(cfg.prizeIds.length, 3);
        assertEq(gacha.activeConfigVersion(), 1);
    }

    function test_TimelockPreventsImmediateConfigActivation() public {
        bytes32[] memory prizes = new bytes32[](2);
        prizes[0] = PRIZE_COMMON;
        prizes[1] = PRIZE_RARE;
        uint32[] memory weights = new uint32[](2);
        weights[0] = 80;
        weights[1] = 20;

        vm.prank(proposer);
        gacha.proposeConfig(2, prizes, weights, MANIFEST_HASH, "ipfs://manifest-v2");

        // 1. Direct EOA cannot bypass TimelockController
        vm.prank(multisigExecutor);
        vm.expectRevert();
        gacha.activateConfig(2);

        // 2. Direct call even from timelock address before minActivationDelay reverts on-chain
        vm.prank(address(timelock));
        vm.expectRevert(
            abi.encodeWithSelector(
                GachaAuditDraw.ActivationTimelockNotElapsed.selector,
                uint64(2),
                uint64(block.timestamp),
                ACTIVATION_DELAY,
                block.timestamp
            )
        );
        gacha.activateConfig(2);

        // 3. Scheduled via TimelockController cannot execute before delay elapses
        bytes memory data = abi.encodeCall(GachaAuditDraw.activateConfig, (2));
        bytes32 salt = keccak256("salt-v2");
        vm.prank(multisigProposer);
        timelock.schedule(address(gacha), 0, data, bytes32(0), salt, ACTIVATION_DELAY);

        vm.prank(multisigExecutor);
        vm.expectRevert();
        timelock.execute(address(gacha), 0, data, bytes32(0), salt);

        // 4. After delay elapses, TimelockController executes activation cleanly
        vm.warp(block.timestamp + ACTIVATION_DELAY);
        vm.prank(multisigExecutor);
        timelock.execute(address(gacha), 0, data, bytes32(0), salt);

        assertEq(gacha.activeConfigVersion(), 2);
    }

    function test_RequestDrawAndFulfillRandomWords() public {
        bytes32 pullId = keccak256("pull-1");
        bytes32 nonce = keccak256("nonce-1");
        GachaAuditDraw.PullAuthorization memory auth = _buildAuth(pullId, nonce, uint64(block.timestamp + 300));
        bytes32 digest = gacha.computePullAuthorizationDigest(auth);

        bytes memory playerSig = _signDigest(PLAYER_PK, digest);
        bytes memory backendSig = _signDigest(BACKEND_SIGNER_PK, digest);

        vm.prank(relayer);
        uint256 requestId = gacha.requestDraw(auth, playerSig, backendSig);

        assertTrue(gacha.isMachineNonceUsed(MACHINE_ID, nonce));

        GachaAuditDraw.Draw memory pendingDraw = gacha.getDraw(pullId);
        assertEq(uint8(pendingDraw.status), uint8(GachaAuditDraw.DrawStatus.PENDING));
        assertEq(pendingDraw.vrfRequestId, requestId);

        // 75 % 100 = 75 -> cumulative weights: 70 (COMMON), 95 (RARE) => PRIZE_RARE
        uint256[] memory words = new uint256[](1);
        words[0] = 75;
        coordinator.fulfillRandomWordsWithOverride(requestId, address(gacha), words);

        GachaAuditDraw.Draw memory fulfilled = gacha.getDraw(pullId);
        assertEq(uint8(fulfilled.status), uint8(GachaAuditDraw.DrawStatus.FULFILLED));
        assertEq(fulfilled.randomWord, 75);
        assertEq(fulfilled.prizeId, PRIZE_RARE);
        assertEq(gacha.previewPrizeForRandomWord(1, 75), PRIZE_RARE);
    }

    function test_RejectsReplayPullIdAndMachineNonce() public {
        bytes32 pullId = keccak256("pull-replay");
        bytes32 nonce = keccak256("nonce-replay");
        GachaAuditDraw.PullAuthorization memory auth = _buildAuth(pullId, nonce, uint64(block.timestamp + 300));
        bytes32 digest = gacha.computePullAuthorizationDigest(auth);

        vm.prank(relayer);
        gacha.requestDraw(auth, _signDigest(PLAYER_PK, digest), _signDigest(BACKEND_SIGNER_PK, digest));

        // Same pullId reverts
        vm.prank(relayer);
        vm.expectRevert(abi.encodeWithSelector(GachaAuditDraw.DrawAlreadyExists.selector, pullId));
        gacha.requestDraw(auth, _signDigest(PLAYER_PK, digest), _signDigest(BACKEND_SIGNER_PK, digest));

        // Different pullId but reused machine nonce reverts
        bytes32 pullId2 = keccak256("pull-replay-2");
        GachaAuditDraw.PullAuthorization memory auth2 = _buildAuth(pullId2, nonce, uint64(block.timestamp + 300));
        bytes32 digest2 = gacha.computePullAuthorizationDigest(auth2);

        vm.prank(relayer);
        vm.expectRevert(
            abi.encodeWithSelector(GachaAuditDraw.MachineNonceAlreadyUsed.selector, MACHINE_ID, nonce)
        );
        gacha.requestDraw(auth2, _signDigest(PLAYER_PK, digest2), _signDigest(BACKEND_SIGNER_PK, digest2));
    }

    function test_RejectsExpiredOrInvalidSignaturesOrPaused() public {
        bytes32 pullId = keccak256("pull-invalid");
        bytes32 nonce = keccak256("nonce-invalid");

        // Expired deadline
        GachaAuditDraw.PullAuthorization memory expiredAuth = _buildAuth(
            pullId,
            nonce,
            uint64(block.timestamp - 1)
        );
        bytes32 expiredDigest = gacha.computePullAuthorizationDigest(expiredAuth);
        vm.prank(relayer);
        vm.expectRevert(
            abi.encodeWithSelector(
                GachaAuditDraw.AuthorizationExpired.selector,
                expiredAuth.deadline,
                block.timestamp
            )
        );
        gacha.requestDraw(
            expiredAuth,
            _signDigest(PLAYER_PK, expiredDigest),
            _signDigest(BACKEND_SIGNER_PK, expiredDigest)
        );

        // Invalid backend signer
        GachaAuditDraw.PullAuthorization memory auth = _buildAuth(pullId, nonce, uint64(block.timestamp + 300));
        bytes32 digest = gacha.computePullAuthorizationDigest(auth);
        vm.prank(relayer);
        vm.expectRevert(abi.encodeWithSelector(GachaAuditDraw.InvalidBackendSigner.selector, vm.addr(ATTACKER_PK)));
        gacha.requestDraw(auth, _signDigest(PLAYER_PK, digest), _signDigest(ATTACKER_PK, digest));

        // Paused blocks requestDraw
        vm.prank(pauser);
        gacha.pause();

        vm.prank(relayer);
        vm.expectRevert();
        gacha.requestDraw(auth, _signDigest(PLAYER_PK, digest), _signDigest(BACKEND_SIGNER_PK, digest));
    }

    function test_CancelPendingDrawIgnoresLateVrfCallback() public {
        bytes32 pullId = keccak256("pull-timeout");
        bytes32 nonce = keccak256("nonce-timeout");
        GachaAuditDraw.PullAuthorization memory auth = _buildAuth(pullId, nonce, uint64(block.timestamp + 300));
        bytes32 digest = gacha.computePullAuthorizationDigest(auth);

        vm.prank(relayer);
        uint256 requestId = gacha.requestDraw(
            auth,
            _signDigest(PLAYER_PK, digest),
            _signDigest(BACKEND_SIGNER_PK, digest)
        );

        // Cannot cancel before minCancelDelay
        bytes32 reasonHash = keccak256("VRF_TIMEOUT");
        vm.prank(operator);
        vm.expectRevert();
        gacha.cancelPendingDraw(pullId, reasonHash);

        vm.warp(block.timestamp + 60);
        vm.prank(operator);
        gacha.cancelPendingDraw(pullId, reasonHash);

        // Late VRF callback must not overwrite CANCELLED draw
        uint256[] memory words = new uint256[](1);
        words[0] = 99;
        coordinator.fulfillRandomWordsWithOverride(requestId, address(gacha), words);

        GachaAuditDraw.Draw memory drawAfter = gacha.getDraw(pullId);
        assertEq(uint8(drawAfter.status), uint8(GachaAuditDraw.DrawStatus.CANCELLED));
        assertEq(drawAfter.prizeId, bytes32(0));
        assertEq(drawAfter.randomWord, 0);
    }

    function test_RecordRefundAllowsOnlyOncePerTerminalPull() public {
        bytes32 pullId = keccak256("pull-refund");
        bytes32 nonce = keccak256("nonce-refund");
        GachaAuditDraw.PullAuthorization memory auth = _buildAuth(pullId, nonce, uint64(block.timestamp + 300));
        bytes32 digest = gacha.computePullAuthorizationDigest(auth);

        vm.prank(relayer);
        gacha.requestDraw(auth, _signDigest(PLAYER_PK, digest), _signDigest(BACKEND_SIGNER_PK, digest));

        bytes32 ledgerHash = keccak256("ledger-entry-1");
        bytes32 reasonHash = keccak256("DISPENSE_FAILED");

        // Cannot refund while PENDING
        vm.prank(refundAttestor);
        vm.expectRevert(
            abi.encodeWithSelector(
                GachaAuditDraw.InvalidDrawStatus.selector,
                pullId,
                GachaAuditDraw.DrawStatus.PENDING
            )
        );
        gacha.recordRefund(pullId, 10_000, ledgerHash, reasonHash);

        vm.warp(block.timestamp + 60);
        vm.prank(operator);
        gacha.cancelPendingDraw(pullId, reasonHash);

        vm.prank(refundAttestor);
        gacha.recordRefund(pullId, 10_000, ledgerHash, reasonHash);

        GachaAuditDraw.RefundRecord memory rec = gacha.getRefund(pullId);
        assertEq(rec.amountIdr, 10_000);
        assertEq(rec.ledgerEntryHash, ledgerHash);

        // Duplicate refund reverts
        vm.prank(refundAttestor);
        vm.expectRevert(abi.encodeWithSelector(GachaAuditDraw.RefundAlreadyRecorded.selector, pullId));
        gacha.recordRefund(pullId, 10_000, ledgerHash, reasonHash);
    }

    function testFuzz_PrizeMappingMatchesCumulativeWeights(uint256 randomWord) public view {
        bytes32 predicted = gacha.previewPrizeForRandomWord(1, randomWord);
        uint256 r = randomWord % 100;
        bytes32 expected = r < 70 ? PRIZE_COMMON : (r < 95 ? PRIZE_RARE : PRIZE_SSR);
        assertEq(predicted, expected);
    }
}
