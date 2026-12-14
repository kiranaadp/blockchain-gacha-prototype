// SPDX-License-Identifier: MIT
pragma solidity ^0.8.24;

/// @title CommitRevealReference
/// @notice Minimal auditable commit-reveal reference used only for controlled benchmarking.
/// @dev It is not the production KapsulChain contract and provides no fiat wallet or payment logic.
contract CommitRevealReference {
    enum Status { NONE, COMMITTED, SEEDED, REVEALED, EXPIRED }

    struct Draw {
        address player;
        address committer;
        bytes32 commitment;
        bytes32 clientSeed;
        bytes32 configHash;
        uint64 revealDeadline;
        uint256 randomWord;
        bytes32 prizeId;
        Status status;
    }

    bytes32[] private _prizeIds;
    uint32[] private _weights;
    uint256 public immutable totalWeight;
    mapping(bytes32 drawId => Draw draw) private _draws;

    event DrawCommitted(bytes32 indexed drawId, address indexed player, bytes32 commitment, bytes32 configHash, uint64 revealDeadline);
    event ClientSeedAdded(bytes32 indexed drawId, bytes32 clientSeed);
    event DrawRevealed(bytes32 indexed drawId, uint256 randomWord, bytes32 prizeId);
    event DrawExpired(bytes32 indexed drawId);

    error InvalidConfiguration();
    error InvalidDrawId();
    error InvalidPlayer();
    error InvalidCommitment();
    error InvalidDeadline();
    error DrawAlreadyExists(bytes32 drawId);
    error DrawNotFound(bytes32 drawId);
    error InvalidDrawStatus(bytes32 drawId, Status status);
    error UnauthorizedPlayer();
    error UnauthorizedCommitter();
    error DeadlineElapsed();
    error DeadlineNotElapsed();
    error InvalidClientSeed();
    error InvalidServerReveal();

    constructor(bytes32[] memory prizeIds, uint32[] memory weights) {
        if (prizeIds.length == 0 || prizeIds.length != weights.length) revert InvalidConfiguration();
        uint256 sum;
        for (uint256 i; i < prizeIds.length; ++i) {
            if (prizeIds[i] == bytes32(0) || weights[i] == 0) revert InvalidConfiguration();
            _prizeIds.push(prizeIds[i]);
            _weights.push(weights[i]);
            sum += weights[i];
        }
        if (sum == 0) revert InvalidConfiguration();
        totalWeight = sum;
    }

    function commitDraw(
        bytes32 drawId,
        address player,
        bytes32 commitment,
        bytes32 configHash,
        uint64 revealDeadline
    ) external {
        if (drawId == bytes32(0)) revert InvalidDrawId();
        if (player == address(0)) revert InvalidPlayer();
        if (commitment == bytes32(0)) revert InvalidCommitment();
        if (revealDeadline <= block.timestamp) revert InvalidDeadline();
        if (_draws[drawId].status != Status.NONE) revert DrawAlreadyExists(drawId);

        _draws[drawId] = Draw({
            player: player,
            committer: msg.sender,
            commitment: commitment,
            clientSeed: bytes32(0),
            configHash: configHash,
            revealDeadline: revealDeadline,
            randomWord: 0,
            prizeId: bytes32(0),
            status: Status.COMMITTED
        });
        emit DrawCommitted(drawId, player, commitment, configHash, revealDeadline);
    }

    function contributeSeed(bytes32 drawId, bytes32 clientSeed) external {
        Draw storage draw = _draws[drawId];
        if (draw.status == Status.NONE) revert DrawNotFound(drawId);
        if (draw.status != Status.COMMITTED) revert InvalidDrawStatus(drawId, draw.status);
        if (msg.sender != draw.player) revert UnauthorizedPlayer();
        if (block.timestamp > draw.revealDeadline) revert DeadlineElapsed();
        if (clientSeed == bytes32(0)) revert InvalidClientSeed();

        draw.clientSeed = clientSeed;
        draw.status = Status.SEEDED;
        emit ClientSeedAdded(drawId, clientSeed);
    }

    function revealDraw(bytes32 drawId, bytes32 serverSeed) external {
        Draw storage draw = _draws[drawId];
        if (draw.status == Status.NONE) revert DrawNotFound(drawId);
        if (draw.status != Status.SEEDED) revert InvalidDrawStatus(drawId, draw.status);
        if (msg.sender != draw.committer) revert UnauthorizedCommitter();
        if (block.timestamp > draw.revealDeadline) revert DeadlineElapsed();
        if (keccak256(abi.encodePacked(serverSeed, drawId)) != draw.commitment) revert InvalidServerReveal();

        uint256 randomWord = uint256(keccak256(abi.encodePacked(serverSeed, draw.clientSeed, drawId, draw.configHash)));
        bytes32 prizeId = _mapPrize(randomWord);
        draw.randomWord = randomWord;
        draw.prizeId = prizeId;
        draw.status = Status.REVEALED;
        emit DrawRevealed(drawId, randomWord, prizeId);
    }

    function expireDraw(bytes32 drawId) external {
        Draw storage draw = _draws[drawId];
        if (draw.status == Status.NONE) revert DrawNotFound(drawId);
        if (draw.status != Status.COMMITTED && draw.status != Status.SEEDED) {
            revert InvalidDrawStatus(drawId, draw.status);
        }
        if (block.timestamp <= draw.revealDeadline) revert DeadlineNotElapsed();
        draw.status = Status.EXPIRED;
        emit DrawExpired(drawId);
    }

    function getDraw(bytes32 drawId) external view returns (Draw memory) {
        return _draws[drawId];
    }

    function _mapPrize(uint256 randomWord) private view returns (bytes32) {
        uint256 bucket = randomWord % totalWeight;
        uint256 cumulative;
        for (uint256 i; i < _weights.length; ++i) {
            cumulative += _weights[i];
            if (bucket < cumulative) return _prizeIds[i];
        }
        revert InvalidConfiguration();
    }
}
