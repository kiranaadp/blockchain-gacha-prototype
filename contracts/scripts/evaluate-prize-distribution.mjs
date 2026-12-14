#!/usr/bin/env node
/**
 * Deterministic 10,000-sample prize-mapping distribution experiment.
 *
 * This checks the weighted interval mapping used by GachaAuditDraw. The
 * SHA-256-derived words are reproducible test vectors, NOT Chainlink VRF
 * outputs and NOT a cryptographic fairness/security test.
 */
import { createHash } from "node:crypto";

const SAMPLE_COUNT = 10_000;
const CONFIG = {
  name: "local-v2-reference",
  prizeIds: ["PRIZE_COMMON", "PRIZE_RARE", "PRIZE_SSR", "PRIZE_SECRET"],
  weights: [50, 30, 15, 5],
};

function percentileNotUsed() {}

function erfc(x) {
  // Numerical approximation (maximum absolute error approximately 1.5e-7).
  const z = Math.abs(x);
  const t = 1 / (1 + 0.5 * z);
  const r = t * Math.exp(
    -z * z - 1.26551223 +
    t * (1.00002368 +
    t * (0.37409196 +
    t * (0.09678418 +
    t * (-0.18628806 +
    t * (0.27886807 +
    t * (-1.13520398 +
    t * (1.48851587 +
    t * (-0.82215223 +
    t * 0.17087277))))))))
  );
  return x >= 0 ? r : 2 - r;
}

function chiSquareSurvivalDf3(statistic) {
  if (!Number.isFinite(statistic) || statistic < 0) {
    throw new Error("Chi-square statistic must be finite and non-negative.");
  }
  const x = statistic / 2;
  return Math.min(1, Math.max(0,
    erfc(Math.sqrt(x)) +
    Math.sqrt((2 * statistic) / Math.PI) * Math.exp(-x)
  ));
}

function selectPrize(randomWord, weights) {
  const totalWeight = weights.reduce((sum, weight) => sum + BigInt(weight), 0n);
  const bucket = randomWord % totalWeight;
  let cumulative = 0n;
  for (let i = 0; i < weights.length; i += 1) {
    cumulative += BigInt(weights[i]);
    if (bucket < cumulative) return i;
  }
  throw new Error("Weighted mapping did not select a prize.");
}

if (CONFIG.prizeIds.length !== CONFIG.weights.length ||
    CONFIG.weights.some((weight) => !Number.isSafeInteger(weight) || weight <= 0)) {
  throw new Error("Invalid prize configuration.");
}

const totalWeight = CONFIG.weights.reduce((sum, weight) => sum + BigInt(weight), 0n);
const counts = CONFIG.weights.map(() => 0);

for (let i = 0; i < SAMPLE_COUNT; i += 1) {
  const digest = createHash("sha256")
    .update(`KapsulChain-distribution-v1-${i}`, "utf8")
    .digest("hex");
  const randomWord = BigInt(`0x${digest}`);
  counts[selectPrize(randomWord, CONFIG.weights)] += 1;
}

const expected = CONFIG.weights.map(
  (weight) => SAMPLE_COUNT * Number(weight) / Number(totalWeight)
);
const chiSquare = counts.reduce(
  (sum, observed, index) => sum + ((observed - expected[index]) ** 2) / expected[index],
  0
);
const degreesOfFreedom = CONFIG.weights.length - 1;
const pValue = degreesOfFreedom === 3
  ? chiSquareSurvivalDf3(chiSquare)
  : null;

const result = {
  experiment: "deterministic_local_weighted_mapping_distribution",
  configuration: CONFIG.name,
  weights: CONFIG.weights,
  total_weight: Number(totalWeight),
  samples: SAMPLE_COUNT,
  seed_method: "SHA-256('KapsulChain-distribution-v1-' + sample_index)",
  random_source_classification: "deterministic reproducible test vectors; not Chainlink VRF",
  mapping: "randomWord % totalWeight followed by cumulative-weight interval selection",
  results: CONFIG.prizeIds.map((prizeId, index) => ({
    prize_id: prizeId,
    weight: CONFIG.weights[index],
    theoretical_probability_pct: CONFIG.weights[index] / Number(totalWeight) * 100,
    expected_count: expected[index],
    observed_count: counts[index],
    observed_frequency_pct: counts[index] / SAMPLE_COUNT * 100,
  })),
  chi_square: {
    statistic: Number(chiSquare.toFixed(6)),
    degrees_of_freedom: degreesOfFreedom,
    p_value_approx: pValue === null ? null : Number(pValue.toFixed(8)),
    alpha: 0.05,
    interpretation: pValue === null
      ? "No p-value calculated for this degrees-of-freedom count."
      : pValue < 0.05
        ? "The deterministic sample differs from the theoretical distribution at alpha=0.05; investigate the mapping or sample generator."
        : "This deterministic sample does not show a statistically significant deviation at alpha=0.05; this is not proof of fairness or VRF security.",
  },
  limitations: [
    "This is a local deterministic mapping experiment, not live Chainlink VRF sampling.",
    "The seed sequence is reproducible and is not an independent random source.",
    "A non-significant goodness-of-fit result does not prove fairness or unpredictability.",
    "Modulo reduction may introduce a tiny non-zero bias when totalWeight does not divide 2^256.",
    "The configuration is the local v2 reference vector (50/30/15/5), not a claim about the currently active testnet configuration."
  ]
};

if (counts.reduce((sum, count) => sum + count, 0) !== SAMPLE_COUNT) {
  throw new Error("Sample accounting mismatch.");
}
console.log(JSON.stringify(result, null, 2));
