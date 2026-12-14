# Local Weighted Prize-Mapping Distribution Experiment

**Date:** 14 December 2026  
**Branch:** research/mysql-concurrency-tests  
**Script:** contracts/scripts/evaluate-prize-distribution.mjs  
**CI evidence:** [Run #24](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49211245184) and the Smart Contracts job in [Run #25](https://github.com/kiranaadp/blockchain-gacha-prototype/actions/runs/49211340840).

## Configuration and method

The experiment evaluates the cumulative-weight mapping used by GachaAuditDraw against the local v2 reference weights 50, 30, 15, and 5 (total weight 100). It generates 10,000 reproducible 256-bit test vectors using SHA-256 over the fixed labels KapsulChain-distribution-v1-{sample_index}. Each word is reduced using randomWord modulo totalWeight and mapped through cumulative weight intervals.

These are deterministic local test vectors. They are not Chainlink VRF outputs and are not an independent sample of production randomness.

## Observed results

| Prize | Weight | Theoretical probability | Expected count | Observed count | Observed frequency |
|---|---:|---:|---:|---:|---:|
| PRIZE_COMMON | 50 | 50% | 5,000 | 4,990 | 49.90% |
| PRIZE_RARE | 30 | 30% | 3,000 | 3,071 | 30.71% |
| PRIZE_SSR | 15 | 15% | 1,500 | 1,441 | 14.41% |
| PRIZE_SECRET | 5 | 5% | 500 | 498 | 4.98% |

Pearson goodness-of-fit result: chi-square = 4.029, degrees of freedom = 3, approximate p-value = 0.25834963, alpha = 0.05. The deterministic sample does not show a statistically significant deviation from the reference distribution at this threshold.

## Interpretation and limitations

The result is a reproducible check that the implemented weighted interval mapping produces counts compatible with the reference weights for this fixed test-vector sequence. A non-significant chi-square result is not proof of fairness, unpredictability, or cryptographic security. The sample generator is deterministic and is not Chainlink VRF. The result must not be described as 10,000 live VRF draws.

Because the mapping uses modulo reduction, a tiny bias remains whenever totalWeight does not divide 2^256. For totalWeight = 100, 2^256 mod 100 = 36, so 36 residues have one additional preimage. This is mathematically negligible but non-zero.

The local v2 reference vector is used for this distribution experiment; it is not asserted to be the currently active Base Sepolia configuration. The experiment therefore does not establish that the deployed configuration has been statistically tested.

## Reproduction

From contracts/:

```bash
node scripts/evaluate-prize-distribution.mjs
```

The script prints a JSON result and is executed by the Smart Contracts CI job. Keep the output and this method description together when citing the experiment.