import { buildModule } from "@nomicfoundation/hardhat-ignition/modules";

// Verified Chainlink VRF v2.5 defaults for Base Sepolia (Chain ID 84532)
// Always verify latest values at https://docs.chain.link/vrf/v2-5/supported-networks before mainnet/testnet deployment.
const BASE_SEPOLIA_VRF_COORDINATOR = "0x5C210eF41CD1a72de73bF76eC39637bB0d3d7BEE";
const BASE_SEPOLIA_KEY_HASH_30_GWEI =
  "0x9e1344a1247c8a1785d0a4681a27152bffdb43666ae5bf7d14d24a5efd44bf71";

export default buildModule("GachaAuditDrawModule", (m) => {
  const admin = m.getParameter("admin", m.getAccount(0));
  const vrfCoordinator = m.getParameter("vrfCoordinator", BASE_SEPOLIA_VRF_COORDINATOR);
  const keyHash = m.getParameter("keyHash", BASE_SEPOLIA_KEY_HASH_30_GWEI);
  const subId = m.getParameter<bigint>("subId");
  const requestConfirmations = m.getParameter("requestConfirmations", 3);
  const callbackGasLimit = m.getParameter("callbackGasLimit", 250_000);
  const numWords = m.getParameter("numWords", 1);
  const nativePayment = m.getParameter("nativePayment", false);
  const minCancelDelay = m.getParameter("minCancelDelay", 300n);

  const gachaAuditDraw = m.contract("GachaAuditDraw", [
    admin,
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
  ]);

  return { gachaAuditDraw };
});
