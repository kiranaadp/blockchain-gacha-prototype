#!/usr/bin/env node
/**
 * Converts completed VRF batch evidence into an indicative IDR cost table.
 * The relayer-paid request transaction is added to the actual subscription debit.
 * The fulfillment receipt is retained for audit but is NOT added separately,
 * because the VRF subscription charge already covers fulfillment/verification work.
 * Requires dated FX assumptions supplied by the operator. Missing data is incomplete.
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
  const fulfillmentReceiptWei = BigInt(x.fulfillment_gas_used) * BigInt(x.fulfillment_effective_gas_price_wei) + BigInt(x.fulfillment_l1_fee_wei);
  const subscriptionLinkJuels = BigInt(x.subscription_link_billed_juels);
  const subscriptionNativeWei = BigInt(x.subscription_native_billed_wei);
  if (subscriptionLinkJuels < 0n || subscriptionNativeWei < 0n) {
    return { sample: x.sample, pull_id: x.pull_id, complete: false, reason: "Subscription balance increased during the sample; isolate funding/withdrawals and unrelated requests before attributing billing." };
  }
  const requestNetworkEth = Number(requestWei) / 1e18;
  const fulfillmentReceiptNetworkEthInformationalOnly = Number(fulfillmentReceiptWei) / 1e18;
  const link = Number(subscriptionLinkJuels) / 1e18;
  const nativeSubscriptionEth = Number(subscriptionNativeWei) / 1e18;
  const relayerRequestCostIdr = requestNetworkEth * ethIdr;
  const subscriptionCostIdr = nativeSubscriptionEth * ethIdr + link * linkIdr;
  const totalIdr = relayerRequestCostIdr + subscriptionCostIdr;
  return {
    sample: x.sample,
    pull_id: x.pull_id,
    complete: true,
    relayer_request_network_eth: requestNetworkEth,
    relayer_request_cost_idr: Number(relayerRequestCostIdr.toFixed(2)),
    subscription_link: link,
    subscription_link_cost_idr: Number((link * linkIdr).toFixed(2)),
    subscription_native_eth: nativeSubscriptionEth,
    subscription_native_cost_idr: Number((nativeSubscriptionEth * ethIdr).toFixed(2)),
    subscription_cost_idr: Number(subscriptionCostIdr.toFixed(2)),
    fulfillment_receipt_network_eth_informational_only: fulfillmentReceiptNetworkEthInformationalOnly,
    indicative_total_idr: Number(totalIdr.toFixed(2)),
  };
});
const complete = rows.filter((x) => x.complete);
const median = (values) => {
  if (values.length === 0) return null;
  const sorted = [...values].sort((a, b) => a - b);
  const middle = Math.floor(sorted.length / 2);
  return sorted.length % 2 === 1
    ? sorted[middle]
    : Number(((sorted[middle - 1] + sorted[middle]) / 2).toFixed(2));
};
const completeTotals = complete.map((x) => x.indicative_total_idr);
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
  median_indicative_idr: median(completeTotals),
  rows,
  limitations: [
    "This is a testnet cost conversion using explicit operator-supplied FX assumptions.",
    "Do not present as production cost or quote it as a production fee.",
    "Subscription balance deltas are attributable to a draw only when no unrelated subscription activity occurs during that sample.",
    "The user's relayer request transaction is added directly (gasUsed × effectiveGasPrice + Base L1 fee).",
    "The fulfillment transaction receipt is retained for audit but is not added separately: the Chainlink subscription debit covers VRF fulfillment/verification service costs, so adding both would risk double-counting.",
    "If request or fulfillment receipt L1 fee fields or subscription deltas are unavailable, that sample is marked incomplete rather than treating the missing fee as zero.",
    "Native and LINK subscription balances may have tiny rounding/display differences; raw integer units are retained in the source batch file."
  ]
};
const outputPath = process.env.VRF_COST_OUTPUT || "vrf-cost-analysis.json";
fs.writeFileSync(outputPath, JSON.stringify(result, null, 2));
console.log(JSON.stringify(result, null, 2));
