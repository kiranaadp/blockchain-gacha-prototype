import { buildModule } from "@nomicfoundation/hardhat-ignition/modules";

// Verified Chainlink VRF v2.5 defaults for Base Sepolia (Chain ID 84532)
// Always verify latest values at https://docs.chain.link/vrf/v2-5/supported-networks before mainnet/testnet deployment.
const BASE_SEPOLIA_VRF_COORDINATOR = "0x5C210eF41CD1a72de73bF76eC39637bB0d3d7BEE";
const BASE_SEPOLIA_KEY_HASH_30_GWEI =
  "0x9e1344a1247c8a1785d0a4681a27152bffdb43666ae5bf7d14d24a5efd44bf71";
const ZERO_ADDRESS = "0x0000000000000000000000000000000000000000";

export default buildModule("GachaAuditDrawModule", (m) => {
  const deployer = m.getAccount(0);
  const governanceProposer = m.getParameter("governanceProposer", deployer);
  const governanceExecutor = m.getParameter("governanceExecutor", deployer);
  const vrfCoordinator = m.getParameter("vrfCoordinator", BASE_SEPOLIA_VRF_COORDINATOR);
  const keyHash = m.getParameter("keyHash", BASE_SEPOLIA_KEY_HASH_30_GWEI);
  const subId = m.getParameter<bigint>("subId");
  const requestConfirmations = m.getParameter("requestConfirmations", 3);
  const callbackGasLimit = m.getParameter("callbackGasLimit", 250_000);
  const numWords = m.getParameter("numWords", 1);
  const nativePayment = m.getParameter("nativePayment", false);
  const minCancelDelay = m.getParameter("minCancelDelay", 300n);
  const minActivationDelay = m.getParameter("minActivationDelay", 300n);
  const timelockMinDelay = m.getParameter("timelockMinDelay", 300n);

  const timelock = m.contract("GachaTimelockController", [
    timelockMinDelay,
    [governanceProposer],
    [governanceExecutor],
    ZERO_ADDRESS,
  ]);

  const gachaAuditDraw = m.contract("GachaAuditDraw", [
    deployer,
    vrfCoordinator,
    {
      keyHash,
      subId,
      requestConfirmations,
      callbackGasLimit,
      numWords,
      nativePayment,
    },
    minCancelDelay,
    minActivationDelay,
  ]);

  // Grant CONFIG_EXECUTOR_ROLE exclusively to the TimelockController, and hand over DEFAULT_ADMIN_ROLE.
  const configExecutorRole = m.staticCall(gachaAuditDraw, "CONFIG_EXECUTOR_ROLE");
  const defaultAdminRole = m.staticCall(gachaAuditDraw, "DEFAULT_ADMIN_ROLE");

  const grantExecutor = m.call(gachaAuditDraw, "grantRole", [configExecutorRole, timelock], {
    id: "grantConfigExecutorToTimelock",
  });
  const grantAdmin = m.call(gachaAuditDraw, "grantRole", [defaultAdminRole, timelock], {
    id: "grantDefaultAdminToTimelock",
    after: [grantExecutor],
  });
  m.call(gachaAuditDraw, "renounceRole", [defaultAdminRole, deployer], {
    id: "renounceDeployerDefaultAdmin",
    after: [grantAdmin],
  });

  return { timelock, gachaAuditDraw };
});
