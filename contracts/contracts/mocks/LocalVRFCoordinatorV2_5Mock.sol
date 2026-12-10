// SPDX-License-Identifier: MIT
pragma solidity ^0.8.24;

import {VRFCoordinatorV2_5Mock} from "@chainlink/contracts/src/v0.8/vrf/mocks/VRFCoordinatorV2_5Mock.sol";

/**
 * @title LocalVRFCoordinatorV2_5Mock
 * @notice Exposes Chainlink's VRFCoordinatorV2_5Mock as a first-class Hardhat artifact
 *         for TypeScript/Viem integration tests and local deployment scripts.
 */
contract LocalVRFCoordinatorV2_5Mock is VRFCoordinatorV2_5Mock {
    constructor(
        uint96 baseFee,
        uint96 gasPrice,
        int256 weiPerUnitLink
    ) VRFCoordinatorV2_5Mock(baseFee, gasPrice, weiPerUnitLink) {}
}
