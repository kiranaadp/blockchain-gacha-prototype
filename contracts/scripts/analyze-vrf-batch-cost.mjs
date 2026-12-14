#!/usr/bin/env node
/**
 * Converts completed VRF batch evidence into a transparent indicative IDR cost table.
 * Requires dated FX assumptions supplied by the operator. Missing L1 fee data is
 * treated as incomplete, never silently assumed to be zero.
 */
import fs from "node:fs";

const inputPath = process.argv[2] || "vrf-batch-results.json";
const ethIdr = Number(process.env.ETH_IDR);
const linkIdr = Number(process.env.LINK_IDR);
const fxTimestamp = process.env.FX_TIMESTAMP?.trim() || "";
const fxSource = process.env.FX_SOURCE?.trim() || "";

if (!Number.isFinite(ethIdr) || ethIdr <= 0 || !Number.isFinite(linkIdr) || linkIdr <= 0) {
  throw new Error("Set positive ETH_IDR and LINK_IDR values from a dated, cited FX source.");
}
if (!fxTimestamp || !fxSource) {
  throw new Error("Set FX_TIMESTAMP and FX_SOURCE so conversion assumptions are traceable.");
}

const batch = JSON.parse(fs.readFileSync(inputPath, "utf8"));
const fulfilled = (batch.samples || []).filter((x) => x.status === "FULFILLED");
const rows = fulfilled.map((x) => {
  const required = [
    x.request_gas_used, x.request_effective_gas_price_wei, x.request_l1_fee_wei,
    x.fulfillment_gas_used, x.fulfillment_effective_gas_price_wei, x.fulfillment_l1_fee_wei,
    x.subscription_link_billed_juels, x.subscription_native_billed_wei,
  ];
  const complete = required.every((v) => v !== undefined && v !== null && String(v) !== "");
  if (!complete) {
    return { sample: x.sample, pull_id: x.pull_id, complete: false, reason: "Missing receipt L1 fee or subscription billing delta." };
  }
  const requestWei = BigInt(x.request_gas_used) * BigInt(x.request_effective_gas_price_wei) + BigInt(x.request_l1_fee_wei);
  const fulfillmentWei = BigInt(x.fulfillment_gas_used) * BigInt(x.fulfillment_effective_gas_price_wei) + BigInt(x.fulfillment_l1_fee_wei);
  const subscriptionLinkJuels = BigInt(x.subscription_link_billed_juels);
  const subscriptionNativeWei = BigInt(x.subscription_native_billed_wei);
  if (subscriptionLinkJuels < 0n || subscriptionNativeWei < 0n) {
    return { sample: x.sample, pull_id: x.pull_id, complete: false, reason: "Subscription balance increased during the sample; isolate funding/withdrawals and unrelated requests before attributing billing." };
  }
  const l2AndL1Eth = Number(requestWei + fulfillmentWei) / 1e18;
  const link = Number(subscriptionLinkJuels) / 1e18;
  const nativeSubscriptionEth = Number(subscriptionNativeWei) / 1e18;
  const chainCostIdr = (l2AndL1Eth + nativeSubscriptionEth) * ethIdr + link * linkIdr;
  return {
    sample: x.sample,
    pull_id: x.pull_id,
    complete: true,
    request_and_fulfillment_network_eth: l2AndL1Eth,
    subscription_link: link,
    subscription_native_eth: nativeSubscriptionEth,
    indicative_total_idr: Number(chainCostIdr.toFixed(2)),
  };
});
const complete = rows.filter((x) => x.complete);
const result = {
  experiment: "indicative_testnet_vrf_cost_conversion",
  source_file: inputPath,
  fx: { eth_idr: ethIdr, link_idr: linkIdr, timestamp: fxTimestamp, source: fxSource },
  completed_samples: fulfilled.length,
  cost_rows_complete: complete.length,
  cost_rows_incomplete: rows.length - complete.length,
  mean_indicative_idr: complete.length
    ? Number((complete.reduce((s, x) => s + x.indicative_total_idr, 0) / complete.length).toFixed(2))
    : null,
  median_indicative_idr: complete.length
    ? [...complete.map((x) => x.indicative_total_idr)].sort((a, b) => a - b)[Math.floor((complete.length - 1) / 2)]
    : null,
  rows,
  limitations: [
    "This is a testnet cost conversion using explicit operator-supplied FX assumptions.",
    "Do not present as production cost or quote it as a production fee.",
    "Subscription balance deltas are attributable to a draw only when no unrelated subscription activity occurs during that sample.",
    "If receipt L1 fee fields are unavailable, that sample is marked incomplete rather than treating the missing fee as zero.",
    "Native and LINK subscription balances may have tiny rounding/display differences; raw integer units are retained in the source batch file."
  ]
};
const outputPath = process.env.VRF_COST_OUTPUT || "vrf-cost-analysis.json";
fs.writeFileSync(outputPath, JSON.stringify(result, null, 2));
console.log(JSON.stringify(result, null, 2));
