import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";

// Synthetic test vectors only: these figures are not research cost observations.
const directory = mkdtempSync(join(tmpdir(), "vrf-cost-unit-"));
try {
  const input = join(directory, "fixture.json");
  const output = join(directory, "cost.json");
  const sample = (sampleNo, requestL1Fee, linkBilled, fulfillmentL1Fee) => ({
    sample: sampleNo,
    status: "FULFILLED",
    pull_id: `0x${String(sampleNo).padStart(64, "0")}`,
    request_gas_used: "100000",
    request_effective_gas_price_wei: "1000000000",
    request_l1_fee_wei: requestL1Fee,
    fulfillment_gas_used: "200000",
    fulfillment_effective_gas_price_wei: "1000000000",
    fulfillment_l1_fee_wei: fulfillmentL1Fee,
    subscription_link_billed_juels: linkBilled,
    subscription_native_billed_wei: "0",
  });
  writeFileSync(input, JSON.stringify({
    samples: [
      sample(1, "1000000000000000", "1000000000000000000", "2000000000000000"),
      sample(2, "2000000000000000", "2000000000000000000", "3000000000000000"),
      sample(3, "1000000000000000", "-1", "2000000000000000"),
    ],
  }));

  const run = spawnSync(process.execPath, [
    resolve("scripts/analyze-vrf-batch-cost.mjs"),
    input,
  ], {
    encoding: "utf8",
    env: {
      ...process.env,
      ETH_IDR: "1000",
      LINK_IDR: "100",
      FX_TIMESTAMP: "2026-12-14T00:00:00Z",
      FX_SOURCE: "synthetic-unit-test-fixture",
      VRF_COST_OUTPUT: output,
    },
  });
  assert.equal(run.status, 0, run.stderr || run.stdout);

  const result = JSON.parse(readFileSync(output, "utf8"));
  assert.equal(result.completed_samples, 3);
  assert.equal(result.cost_rows_complete, 2);
  assert.equal(result.cost_rows_incomplete, 1);
  assert.equal(result.rows[0].relayer_request_cost_idr, 1.1);
  assert.equal(result.rows[0].subscription_link_cost_idr, 100);
  assert.equal(result.rows[0].fulfillment_receipt_network_eth_informational_only, 0.0022);
  assert.equal(result.rows[0].indicative_total_idr, 101.1);
  assert.equal(result.rows[2].complete, false);
  assert.equal(result.median_indicative_idr, 151.6);

  console.log("VRF cost analyzer self-test passed: subscription billing is not double-counted and median is correct.");
} finally {
  rmSync(directory, { recursive: true, force: true });
}
