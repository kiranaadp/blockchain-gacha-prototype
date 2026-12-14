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
  const sample = (sampleNo, requestL1Fee, linkBilled, fulfillmentL1Fee, options = {}) => ({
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
    subscription_native_billed_wei: options.nativeBilled ?? "0",
    coordinator_payment: options.coordinatorPayment ?? linkBilled,
    coordinator_native_payment: options.nativePayment ?? false,
    coordinator_fulfillment_success: true,
  });
  writeFileSync(input, JSON.stringify({
    samples: [
      sample(1, "1000000000000000", "1000000000000000000", "2000000000000000"),
      sample(2, "2000000000000000", "2000000000000000000", "3000000000000000"),
      sample(3, "1000000000000000", "-1", "2000000000000000"),
      sample(4, "1000000000000000", "2000000000000000000", "2000000000000000", { coordinatorPayment: "1000000000000000000" }),
      sample(5, "1000000000000000", "0", "2000000000000000", { nativePayment: true, nativeBilled: "1000000000000000000", coordinatorPayment: "1000000000000000000" }),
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
  assert.equal(result.completed_samples, 5);
  assert.equal(result.cost_rows_complete, 3);
  assert.equal(result.cost_rows_incomplete, 2);
  assert.equal(result.rows[0].relayer_request_cost_idr, 1.1);
  assert.equal(result.rows[0].subscription_link_cost_idr, 100);
  assert.equal(result.rows[0].fulfillment_receipt_network_eth_informational_only, 0.0022);
  assert.equal(result.rows[0].indicative_total_idr, 101.1);
  assert.equal(result.rows[2].complete, false);
  assert.match(result.rows[3].reason, /does not reconcile exactly/);
  assert.equal(result.rows[4].subscription_native_cost_idr, 1000);
  assert.equal(result.rows[4].indicative_total_idr, 1001.1);
  assert.equal(result.median_indicative_idr, 202.1);

  console.log("VRF cost analyzer self-test passed: LINK/native billing reconciles to coordinator events, mismatches are excluded, and totals avoid double-counting.");
} finally {
  rmSync(directory, { recursive: true, force: true });
}
