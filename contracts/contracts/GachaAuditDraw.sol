// SPDX-License-Identifier: MIT
pragma solidity ^0.8.24;

import {AccessControl} from "@openzeppelin/contracts/access/AccessControl.sol";
import {Pausable} from "@openzeppelin/contracts/utils/Pausable.sol";
import {ECDSA} from "@openzeppelin/contracts/utils/cryptography/ECDSA.sol";
import {EIP712} from "@openzeppelin/contracts/utils/cryptography/EIP712.sol";
import {VRFConsumerBaseV2Plus} from "@chainlink/contracts/src/v0.8/vrf/VRFConsumerBaseV2Plus.sol";
import {VRFV2PlusClient} from "@chainlink/contracts/src/v0.8/vrf/libraries/VRFV2PlusClient.sol";

/**
 * @title GachaAuditDraw
 * @notice Audit and verifiable randomness contract for the Hybrid O2O Blockchain Gacha system.
 * @dev Manages immutable probability configs per version, dual-signed EIP-712 pull authorizations,
 *      Chainlink VRF v2.5 draw requests/fulfillments, deterministic prize mapping, and on-chain
 *      refund audit records. Fiat balances and ledger mutations remain off-chain in MySQL.
 */
contract GachaAuditDraw is AccessControl, EIP712, Pausable, VRFConsumerBaseV2Plus {
    // -------------------------------------------------------------------------
    // Roles
    // -------------------------------------------------------------------------
    bytes32 public constant CONFIG_PROPOSER_ROLE = keccak256("CONFIG_PROPOSER_ROLE");
    bytes32 public constant CONFIG_EXECUTOR_ROLE = keccak256("CONFIG_EXECUTOR_ROLE");
    bytes32 public constant MACHINE_ADMIN_ROLE = keccak256("MACHINE_ADMIN_ROLE");
    bytes32 public constant DRAW_RELAYER_ROLE = keccak256("DRAW_RELAYER_ROLE");
    bytes32 public constant BACKEND_SIGNER_ROLE = keccak256("BACKEND_SIGNER_ROLE");
    bytes32 public constant OPERATOR_ROLE = keccak256("OPERATOR_ROLE");
    bytes32 public constant REFUND_ATTESTOR_ROLE = keccak256("REFUND_ATTESTOR_ROLE");
    bytes32 public constant PAUSER_ROLE = keccak256("PAUSER_ROLE");

    // -------------------------------------------------------------------------
    // EIP-712 Typehash
    // -------------------------------------------------------------------------
    bytes32 public constant PULL_AUTHORIZATION_TYPEHASH = keccak256(
        "PullAuthorization(bytes32 pullId,address player,bytes32 machineId,bytes32 machineNonce,uint64 configVersion,uint256 priceIdr,uint64 deadline)"
    );

    // -------------------------------------------------------------------------
    // Types
    // -------------------------------------------------------------------------
    enum DrawStatus {
        NONE,
        PENDING,
        FULFILLED,
        CANCELLED
    }

    struct VrfConfig {
        bytes32 keyHash;
        uint256 subId;
        uint16 requestConfirmations;
        uint32 callbackGasLimit;
        uint32 numWords;
        bool nativePayment;
    }

    struct Config {
        uint64 configVersion;
        bytes32 configHash;
        bytes32 manifestHash;
        string manifestURI;
        uint256 totalWeight;
        bytes32[] prizeIds;
        uint32[] weights;
        uint64 proposedAt;
        uint64 activatedAt;
        bool exists;
    }

    struct PullAuthorization {
        bytes32 pullId;
        address player;
        bytes32 machineId;
        bytes32 machineNonce;
        uint64 configVersion;
        uint256 priceIdr;
        uint64 deadline;
    }

    struct Draw {
        bytes32 pullId;
        address player;
        bytes32 machineId;
        uint64 configVersion;
        bytes32 configHash;
        uint256 priceIdr;
        uint256 vrfRequestId;
        uint256 randomWord;
        bytes32 prizeId;
        uint64 requestedAt;
        uint64 fulfilledAt;
        DrawStatus status;
    }

    struct RefundRecord {
        bytes32 pullId;
        uint256 amountIdr;
        bytes32 ledgerEntryHash;
        bytes32 reasonHash;
        uint64 recordedAt;
    }

    // -------------------------------------------------------------------------
    // State
    // -------------------------------------------------------------------------
    VrfConfig private _vrfConfig;
    uint64 public activeConfigVersion;
    uint64 public minCancelDelay;
    uint64 public minActivationDelay;

    mapping(uint64 version => Config config) private _configs;
    mapping(bytes32 machineId => bool active) private _activeMachines;
    mapping(bytes32 nonceKey => bool used) private _usedMachineNonces;
    mapping(bytes32 pullId => Draw draw) private _draws;
    mapping(uint256 requestId => bytes32 pullId) private _vrfRequestToPullId;
    mapping(bytes32 pullId => RefundRecord refund) private _refunds;

    // -------------------------------------------------------------------------
    // Events
    // -------------------------------------------------------------------------
    event ConfigProposed(
        uint64 indexed version,
        bytes32 indexed configHash,
        bytes32 manifestHash,
        address indexed proposer
    );
    event ConfigActivated(
        uint64 indexed version,
        bytes32 indexed configHash,
        uint64 activatedAt
    );
    event MachineRegistered(bytes32 indexed machineId, bool active);
    event DrawRequested(
        bytes32 indexed pullId,
        address indexed player,
        bytes32 indexed machineId,
        uint64 version,
        uint256 priceIdr,
        uint256 requestId
    );
    event DrawFulfilled(
        bytes32 indexed pullId,
        uint256 indexed requestId,
        uint256 randomWord,
        bytes32 prizeId,
        uint64 version,
        bytes32 configHash
    );
    event DrawCancelled(bytes32 indexed pullId, bytes32 reasonHash);
    event RefundRecorded(
        bytes32 indexed pullId,
        uint256 amountIdr,
        bytes32 ledgerEntryHash,
        bytes32 reasonHash
    );
    event VrfConfigUpdated(
        bytes32 keyHash,
        uint256 subId,
        uint16 requestConfirmations,
        uint32 callbackGasLimit,
        uint32 numWords,
        bool nativePayment
    );
    event MinCancelDelayUpdated(uint64 minCancelDelay);
    event MinActivationDelayUpdated(uint64 minActivationDelay);

    // -------------------------------------------------------------------------
    // Errors
    // -------------------------------------------------------------------------
    error InvalidAdminAddress();
    error InvalidVrfConfig();
    error InvalidConfigVersion();
    error ConfigAlreadyExists(uint64 version);
    error ConfigDoesNotExist(uint64 version);
    error ConfigAlreadyActive(uint64 version);
    error ActivationTimelockNotElapsed(
        uint64 version,
        uint64 proposedAt,
        uint64 minDelay,
        uint256 currentTimestamp
    );
    error EmptyPrizeArray();
    error ArrayLengthMismatch(uint256 prizeIdsLength, uint256 weightsLength);
    error InvalidPrizeId(uint256 index);
    error ZeroWeight(uint256 index);
    error ZeroManifestHash();
    error InvalidMachineId();
    error InvalidPullId();
    error InvalidPlayerAddress();
    error InvalidPriceIdr();
    error InvalidMachineNonce();
    error AuthorizationExpired(uint64 deadline, uint256 currentTimestamp);
    error MachineNotActive(bytes32 machineId);
    error MachineNonceAlreadyUsed(bytes32 machineId, bytes32 machineNonce);
    error ConfigNotActive(uint64 requestedVersion, uint64 activeVersion);
    error DrawAlreadyExists(bytes32 pullId);
    error InvalidPlayerSignature(address recovered, address expected);
    error InvalidBackendSigner(address recovered);
    error EmptyRandomWords();
    error InvalidDrawStatus(bytes32 pullId, DrawStatus status);
    error CancelTooEarly(uint64 requestedAt, uint64 minDelay, uint256 currentTimestamp);
    error RefundAlreadyRecorded(bytes32 pullId);
    error InvalidRefundAmount(uint256 amountIdr, uint256 drawPriceIdr);
    error ZeroHash();

    // -------------------------------------------------------------------------
    // Constructor
    // -------------------------------------------------------------------------
    /**
     * @param admin Initial DEFAULT_ADMIN_ROLE holder (e.g., deployer or TimelockController).
     * @param vrfCoordinator Chainlink VRF v2.5 coordinator address.
     * @param initialVrfConfig Deployment-specific Chainlink VRF v2.5 configuration.
     * @param initialMinCancelDelay Minimum seconds before a PENDING draw may be cancelled.
     * @param initialMinActivationDelay Minimum seconds between proposeConfig and activateConfig.
     */
    constructor(
        address admin,
        address vrfCoordinator,
        VrfConfig memory initialVrfConfig,
        uint64 initialMinCancelDelay,
        uint64 initialMinActivationDelay
    ) EIP712("GachaAuditDraw", "1") VRFConsumerBaseV2Plus(vrfCoordinator) {
        if (admin == address(0)) {
            revert InvalidAdminAddress();
        }
        _validateVrfConfig(initialVrfConfig);

        _grantRole(DEFAULT_ADMIN_ROLE, admin);
        _vrfConfig = initialVrfConfig;
        minCancelDelay = initialMinCancelDelay;
        minActivationDelay = initialMinActivationDelay;

        emit VrfConfigUpdated(
            initialVrfConfig.keyHash,
            initialVrfConfig.subId,
            initialVrfConfig.requestConfirmations,
            initialVrfConfig.callbackGasLimit,
            initialVrfConfig.numWords,
            initialVrfConfig.nativePayment
        );
        emit MinCancelDelayUpdated(initialMinCancelDelay);
        emit MinActivationDelayUpdated(initialMinActivationDelay);
    }

    // -------------------------------------------------------------------------
    // Configuration & Governance
    // -------------------------------------------------------------------------
    /**
     * @notice Propose a new immutable probability configuration version.
     */
    function proposeConfig(
        uint64 version,
        bytes32[] calldata prizeIds,
        uint32[] calldata weights,
        bytes32 manifestHash,
        string calldata manifestURI
    ) external onlyRole(CONFIG_PROPOSER_ROLE) {
        if (version == 0) {
            revert InvalidConfigVersion();
        }
        if (_configs[version].exists) {
            revert ConfigAlreadyExists(version);
        }
        if (prizeIds.length == 0) {
            revert EmptyPrizeArray();
        }
        if (prizeIds.length != weights.length) {
            revert ArrayLengthMismatch(prizeIds.length, weights.length);
        }
        if (manifestHash == bytes32(0)) {
            revert ZeroManifestHash();
        }

        uint256 totalWeight = 0;
        for (uint256 i = 0; i < prizeIds.length; i++) {
            if (prizeIds[i] == bytes32(0)) {
                revert InvalidPrizeId(i);
            }
            if (weights[i] == 0) {
                revert ZeroWeight(i);
            }
            totalWeight += uint256(weights[i]);
        }

        bytes32 configHash = keccak256(abi.encode(version, prizeIds, weights, manifestHash));

        Config storage cfg = _configs[version];
        cfg.configVersion = version;
        cfg.configHash = configHash;
        cfg.manifestHash = manifestHash;
        cfg.manifestURI = manifestURI;
        cfg.totalWeight = totalWeight;
        cfg.prizeIds = prizeIds;
        cfg.weights = weights;
        cfg.proposedAt = uint64(block.timestamp);
        cfg.exists = true;

        emit ConfigProposed(version, configHash, manifestHash, msg.sender);
    }

    /**
     * @notice Activate a previously proposed configuration version after the activation timelock elapses.
     */
    function activateConfig(uint64 version) external onlyRole(CONFIG_EXECUTOR_ROLE) {
        Config storage cfg = _configs[version];
        if (!cfg.exists) {
            revert ConfigDoesNotExist(version);
        }
        if (activeConfigVersion == version) {
            revert ConfigAlreadyActive(version);
        }
        if (block.timestamp < uint256(cfg.proposedAt) + uint256(minActivationDelay)) {
            revert ActivationTimelockNotElapsed(
                version,
                cfg.proposedAt,
                minActivationDelay,
                block.timestamp
            );
        }

        uint64 nowTs = uint64(block.timestamp);
        cfg.activatedAt = nowTs;
        activeConfigVersion = version;

        emit ConfigActivated(version, cfg.configHash, nowTs);
    }

    /**
     * @notice Register and activate a physical gacha machine identifier.
     */
    function registerMachine(bytes32 machineId) external onlyRole(MACHINE_ADMIN_ROLE) {
        _setMachineStatus(machineId, true);
    }

    /**
     * @notice Update an existing or new machine's active status.
     */
    function setMachineStatus(bytes32 machineId, bool active) external onlyRole(MACHINE_ADMIN_ROLE) {
        _setMachineStatus(machineId, active);
    }

    /**
     * @notice Update Chainlink VRF v2.5 request parameters.
     */
    function setVrfConfig(VrfConfig calldata newVrfConfig) external onlyRole(DEFAULT_ADMIN_ROLE) {
        _validateVrfConfig(newVrfConfig);
        _vrfConfig = newVrfConfig;

        emit VrfConfigUpdated(
            newVrfConfig.keyHash,
            newVrfConfig.subId,
            newVrfConfig.requestConfirmations,
            newVrfConfig.callbackGasLimit,
            newVrfConfig.numWords,
            newVrfConfig.nativePayment
        );
    }

    /**
     * @notice Update the minimum wait time before a PENDING draw may be cancelled.
     */
    function setMinCancelDelay(uint64 newMinCancelDelay) external onlyRole(DEFAULT_ADMIN_ROLE) {
        minCancelDelay = newMinCancelDelay;
        emit MinCancelDelayUpdated(newMinCancelDelay);
    }

    /**
     * @notice Update the minimum timelock delay between config proposal and activation.
     */
    function setMinActivationDelay(uint64 newMinActivationDelay) external onlyRole(DEFAULT_ADMIN_ROLE) {
        minActivationDelay = newMinActivationDelay;
        emit MinActivationDelayUpdated(newMinActivationDelay);
    }

    function pause() external onlyRole(PAUSER_ROLE) {
        _pause();
    }

    function unpause() external onlyRole(PAUSER_ROLE) {
        _unpause();
    }

    // -------------------------------------------------------------------------
    // Draw Lifecycle
    // -------------------------------------------------------------------------
    /**
     * @notice Verify player and backend EIP-712 authorizations and request Chainlink VRF randomness.
     * @dev Marks pullId and machine nonce as consumed before calling the VRF coordinator.
     */
    function requestDraw(
        PullAuthorization calldata auth,
        bytes calldata playerSig,
        bytes calldata backendSig
    ) external onlyRole(DRAW_RELAYER_ROLE) whenNotPaused returns (uint256 requestId) {
        bytes32 nonceKey = _validatePullAuthorization(auth);
        _verifyPullSignatures(auth, playerSig, backendSig);

        // Persist uniqueness guards before external VRF call.
        _usedMachineNonces[nonceKey] = true;

        Config storage cfg = _configs[auth.configVersion];
        Draw storage draw = _draws[auth.pullId];
        draw.pullId = auth.pullId;
        draw.player = auth.player;
        draw.machineId = auth.machineId;
        draw.configVersion = auth.configVersion;
        draw.configHash = cfg.configHash;
        draw.priceIdr = auth.priceIdr;
        draw.requestedAt = uint64(block.timestamp);
        draw.status = DrawStatus.PENDING;

        requestId = _requestVrfRandomness();
        draw.vrfRequestId = requestId;
        _vrfRequestToPullId[requestId] = auth.pullId;

        emit DrawRequested(
            auth.pullId,
            auth.player,
            auth.machineId,
            auth.configVersion,
            auth.priceIdr,
            requestId
        );
    }

    /**
     * @notice Chainlink VRF v2.5 callback. Ignores late callbacks if the draw is no longer PENDING.
     */
    function fulfillRandomWords(
        uint256 requestId,
        uint256[] calldata randomWords
    ) internal override {
        if (randomWords.length == 0) {
            revert EmptyRandomWords();
        }

        bytes32 pullId = _vrfRequestToPullId[requestId];
        Draw storage draw = _draws[pullId];
        if (draw.status != DrawStatus.PENDING) {
            return;
        }

        uint256 randomWord = randomWords[0];
        Config storage cfg = _configs[draw.configVersion];
        bytes32 selectedPrizeId = _selectPrize(cfg, randomWord);

        draw.randomWord = randomWord;
        draw.prizeId = selectedPrizeId;
        draw.fulfilledAt = uint64(block.timestamp);
        draw.status = DrawStatus.FULFILLED;

        emit DrawFulfilled(
            pullId,
            requestId,
            randomWord,
            selectedPrizeId,
            draw.configVersion,
            draw.configHash
        );
    }

    /**
     * @notice Cancel a PENDING draw after the policy timeout so off-chain refund can proceed.
     */
    function cancelPendingDraw(
        bytes32 pullId,
        bytes32 reasonHash
    ) external onlyRole(OPERATOR_ROLE) {
        if (reasonHash == bytes32(0)) {
            revert ZeroHash();
        }

        Draw storage draw = _draws[pullId];
        if (draw.status != DrawStatus.PENDING) {
            revert InvalidDrawStatus(pullId, draw.status);
        }
        if (block.timestamp < uint256(draw.requestedAt) + uint256(minCancelDelay)) {
            revert CancelTooEarly(draw.requestedAt, minCancelDelay, block.timestamp);
        }

        draw.status = DrawStatus.CANCELLED;
        emit DrawCancelled(pullId, reasonHash);
    }

    /**
     * @notice Record an on-chain audit proof for an off-chain fiat refund.
     */
    function recordRefund(
        bytes32 pullId,
        uint256 amountIdr,
        bytes32 ledgerEntryHash,
        bytes32 reasonHash
    ) external onlyRole(REFUND_ATTESTOR_ROLE) {
        Draw storage draw = _draws[pullId];
        if (draw.status != DrawStatus.CANCELLED && draw.status != DrawStatus.FULFILLED) {
            revert InvalidDrawStatus(pullId, draw.status);
        }
        if (_refunds[pullId].recordedAt != 0) {
            revert RefundAlreadyRecorded(pullId);
        }
        if (amountIdr == 0 || amountIdr > draw.priceIdr) {
            revert InvalidRefundAmount(amountIdr, draw.priceIdr);
        }
        if (ledgerEntryHash == bytes32(0) || reasonHash == bytes32(0)) {
            revert ZeroHash();
        }

        _refunds[pullId] = RefundRecord({
            pullId: pullId,
            amountIdr: amountIdr,
            ledgerEntryHash: ledgerEntryHash,
            reasonHash: reasonHash,
            recordedAt: uint64(block.timestamp)
        });

        emit RefundRecorded(pullId, amountIdr, ledgerEntryHash, reasonHash);
    }

    // -------------------------------------------------------------------------
    // Views
    // -------------------------------------------------------------------------
    function getConfig(uint64 version) external view returns (Config memory) {
        return _configs[version];
    }

    function getDraw(bytes32 pullId) external view returns (Draw memory) {
        return _draws[pullId];
    }

    function getRefund(bytes32 pullId) external view returns (RefundRecord memory) {
        return _refunds[pullId];
    }

    function getVrfConfig() external view returns (VrfConfig memory) {
        return _vrfConfig;
    }

    function isMachineActive(bytes32 machineId) external view returns (bool) {
        return _activeMachines[machineId];
    }

    function isMachineNonceUsed(bytes32 machineId, bytes32 machineNonce) external view returns (bool) {
        return _usedMachineNonces[keccak256(abi.encode(machineId, machineNonce))];
    }

    function computePullAuthorizationDigest(
        PullAuthorization calldata auth
    ) external view returns (bytes32) {
        return _hashTypedDataV4(_hashPullAuthorization(auth));
    }

    /**
     * @notice Deterministically re-compute the prize ID for a given config version and random word.
     */
    function previewPrizeForRandomWord(
        uint64 configVersion,
        uint256 randomWord
    ) external view returns (bytes32) {
        Config storage cfg = _configs[configVersion];
        if (!cfg.exists) {
            revert ConfigDoesNotExist(configVersion);
        }
        return _selectPrize(cfg, randomWord);
    }

    // -------------------------------------------------------------------------
    // Internal Helpers
    // -------------------------------------------------------------------------
    function _setMachineStatus(bytes32 machineId, bool active) internal {
        if (machineId == bytes32(0)) {
            revert InvalidMachineId();
        }
        _activeMachines[machineId] = active;
        emit MachineRegistered(machineId, active);
    }

    function _validateVrfConfig(VrfConfig memory vrfConfig) internal pure {
        if (
            vrfConfig.keyHash == bytes32(0) ||
            vrfConfig.subId == 0 ||
            vrfConfig.callbackGasLimit == 0 ||
            vrfConfig.numWords != 1
        ) {
            revert InvalidVrfConfig();
        }
    }

    function _validatePullAuthorization(
        PullAuthorization calldata auth
    ) internal view returns (bytes32 nonceKey) {
        if (auth.pullId == bytes32(0)) {
            revert InvalidPullId();
        }
        if (_draws[auth.pullId].status != DrawStatus.NONE) {
            revert DrawAlreadyExists(auth.pullId);
        }
        if (auth.player == address(0)) {
            revert InvalidPlayerAddress();
        }
        if (auth.priceIdr == 0) {
            revert InvalidPriceIdr();
        }
        if (block.timestamp > auth.deadline) {
            revert AuthorizationExpired(auth.deadline, block.timestamp);
        }
        if (!_activeMachines[auth.machineId]) {
            revert MachineNotActive(auth.machineId);
        }
        if (auth.machineNonce == bytes32(0)) {
            revert InvalidMachineNonce();
        }

        nonceKey = keccak256(abi.encode(auth.machineId, auth.machineNonce));
        if (_usedMachineNonces[nonceKey]) {
            revert MachineNonceAlreadyUsed(auth.machineId, auth.machineNonce);
        }

        if (activeConfigVersion == 0 || auth.configVersion != activeConfigVersion) {
            revert ConfigNotActive(auth.configVersion, activeConfigVersion);
        }

        Config storage cfg = _configs[auth.configVersion];
        if (!cfg.exists || cfg.totalWeight == 0 || cfg.prizeIds.length == 0) {
            revert ConfigDoesNotExist(auth.configVersion);
        }
    }

    function _verifyPullSignatures(
        PullAuthorization calldata auth,
        bytes calldata playerSig,
        bytes calldata backendSig
    ) internal view {
        bytes32 digest = _hashTypedDataV4(_hashPullAuthorization(auth));
        address recoveredPlayer = ECDSA.recover(digest, playerSig);
        if (recoveredPlayer != auth.player) {
            revert InvalidPlayerSignature(recoveredPlayer, auth.player);
        }

        address recoveredBackend = ECDSA.recover(digest, backendSig);
        if (!hasRole(BACKEND_SIGNER_ROLE, recoveredBackend)) {
            revert InvalidBackendSigner(recoveredBackend);
        }
    }

    function _requestVrfRandomness() internal returns (uint256) {
        VrfConfig memory vrf = _vrfConfig;
        return s_vrfCoordinator.requestRandomWords(
            VRFV2PlusClient.RandomWordsRequest({
                keyHash: vrf.keyHash,
                subId: vrf.subId,
                requestConfirmations: vrf.requestConfirmations,
                callbackGasLimit: vrf.callbackGasLimit,
                numWords: vrf.numWords,
                extraArgs: VRFV2PlusClient._argsToBytes(
                    VRFV2PlusClient.ExtraArgsV1({nativePayment: vrf.nativePayment})
                )
            })
        );
    }

    function _hashPullAuthorization(
        PullAuthorization calldata auth
    ) internal pure returns (bytes32) {
        return keccak256(
            abi.encode(
                PULL_AUTHORIZATION_TYPEHASH,
                auth.pullId,
                auth.player,
                auth.machineId,
                auth.machineNonce,
                auth.configVersion,
                auth.priceIdr,
                auth.deadline
            )
        );
    }

    function _selectPrize(
        Config storage cfg,
        uint256 randomWord
    ) internal view returns (bytes32) {
        uint256 r = randomWord % cfg.totalWeight;
        uint256 cumulativeWeight = 0;
        uint256 len = cfg.weights.length;

        for (uint256 i = 0; i < len; i++) {
            cumulativeWeight += uint256(cfg.weights[i]);
            if (cumulativeWeight > r) {
                return cfg.prizeIds[i];
            }
        }
        return cfg.prizeIds[len - 1];
    }
}
