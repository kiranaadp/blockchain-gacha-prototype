import { createHash } from "node:crypto";
import { writeFileSync } from "node:fs";
import { network } from "hardhat";

const contractAddress = process.env.GACHA_CONTRACT_ADDRESS?.trim() as `0x${string}` | undefined;
const sampleCount = Number(process.env.MAPPING_SAMPLES ?? "10000");
const outputPath = process.env.MAPPING_OUTPUT?.trim() || "deployed-mapping-results.json";

if (!contractAddress) throw new Error("GACHA_CONTRACT_ADDRESS is required.");
if (!Number.isInteger(sampleCount) || sampleCount < 1000 || sampleCount > 1000000) {
  throw new Error("MAPPING_SAMPLES must be an integer between 1,000 and 1,000,000.");
}

const { viem } = await network.create();
const client = await viem.getPublicClient();
const chainId = await client.getChainId();
if (chainId !== 84532) throw new Error(`Expected Base Sepolia (84532), got ${chainId}.`);
const contract = await viem.getContractAt("GachaAuditDraw", contractAddress);
const version = await contract.read.activeConfigVersion();
if (version === 0n) throw new Error("No active on-chain prize configuration.");
const config = await contract.read.getConfig([version]);
const weights = config.weights.map((x) => BigInt(x));
const prizeIds = config.prizeIds.map((x) => String(x));
const totalWeight = weights.reduce((a, b) => a + b, 0n);
if (weights.length === 0 || weights.length !== prizeIds.length || totalWeight === 0n) {
  throw new Error("Invalid active on-chain prize configuration.");
}

const counts = weights.map(() => 0);
for (let i = 0; i < sampleCount; i += 1) {
  const hex = createHash("sha256").update(`KapsulChain-deployed-config-v1-${i}`).digest("hex");
  let bucket = BigInt(`0x${hex}`) % totalWeight;
  let selected = weights.length - 1;
  for (let j = 0; j < weights.length; j += 1) {
    if (bucket < weights[j]) { selected = j; break; }
    bucket -= weights[j];
  }
  counts[selected] += 1;
}

const rows = prizeIds.map((prizeId, i) => {
  const expected = sampleCount * Number(weights[i]) / Number(totalWeight);
  return {
    prize_id: prizeId,
    weight: weights[i].toString(),
    expected_count: expected,
    observed_count: counts[i],
    observed_frequency_pct: Number((counts[i] / sampleCount * 100).toFixed(4)),
  };
});
const chiSquare = rows.reduce((sum, row) => sum + ((row.observed_count - row.expected_count) ** 2) / row.expected_count, 0);
const result = {
  experiment: "active_deployed_config_deterministic_mapping_check",
  network: "Base Sepolia",
  chain_id: chainId,
  contract: contractAddress,
  active_config_version: version.toString(),
  config_hash: config.configHash,
  manifest_hash: config.manifestHash,
  sample_count: sampleCount,
  test_vector_method: "SHA-256('KapsulChain-deployed-config-v1-' + sample_index)",
  random_source: "deterministic reproducible vectors; not Chainlink VRF",
  mapping: "randomWord % totalWeight then cumulative-weight selection",
  total_weight: totalWeight.toString(),
  chi_square_statistic_descriptive_only: Number(chiSquare.toFixed(6)),
  degrees_of_freedom: Math.max(0, weights.length - 1),
  results: rows,
  limitations: [
    "This checks mapping consistency for the active deployed configuration using deterministic vectors.",
    "It does not sample Chainlink VRF and does not establish fairness, unpredictability, or cryptographic security.",
    "It is not a live draw and does not incur a VRF request.",
    "Modulo reduction may introduce a tiny non-zero bias when totalWeight does not divide 2^256."
  ]
};
writeFileSync(outputPath, JSON.stringify(result, null, 2));
console.log(JSON.stringify(result, null, 2));
