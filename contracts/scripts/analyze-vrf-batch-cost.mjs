#!/usr/bin/env node
/**
 * Converts completed VRF batch evidence into an indicative IDR cost table.
 * The relayer-paid request transaction is added to the exact coordinator-reported
 * VRF fulfillment payment. The coordinator payment must reconcile to the observed
 * subscription balance delta. The fulfilling oracle's receipt is audit-only.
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
    x.coordinator_payment, x.coordinator_native_payment, x.coordinator_fulfillment_success,
  ];
  const complete = required.every((v) => v !== undefined && v !== null && String(v) !== "");
  if (!complete) {
    return { sample: x.sample, pull_id: x.pull_id, complete: false, reason: "Missing request/fulfillment receipt, coordinator billing event, or subscription balance delta." };
  }
  const requestWei = BigInt(x.request_gas_used) * BigInt(x.request_effective_gas_price_wei) + BigInt(x.request_l1_fee_wei);
  const fulfillmentReceiptWei = BigInt(x.fulfillment_gas_used) * BigInt(x.fulfillment_effective_gas_price_wei) + BigInt(x.fulfillment_l1_fee_wei);
  const subscriptionLinkJuels = BigInt(x.subscription_link_billed_juels);
  const subscriptionNativeWei = BigInt(x.subscription_native_billed_wei);
  if (subscriptionLinkJuels < 0n || subscriptionNativeWei < 0n) {
    return { sample: x.sample, pull_id: x.pull_id, complete: false, reason: "Subscription balance increased during the sample; isolate funding/withdrawals and unrelated requests before attributing billing." };
  }
  if (x.coordinator_fulfillment_success !== true) {
    return { sample: x.sample, pull_id: x.pull_id, complete: false, reason: "Coordinator RandomWordsFulfilled event does not report success=true." };
  }
  const coordinatorPayment = BigInt(x.coordinator_payment);
  if (coordinatorPayment < 0n) {
    return { sample: x.sample, pull_id: x.pull_id, complete: false, reason: "Coordinator-reported payment is negative." };
  }
  const nativePayment = x.coordinator_native_payment === true || String(x.coordinator_native_payment).toLowerCase() === "true";
  const expectedLinkDelta = nativePayment ? 0n : coordinatorPayment;
  const expectedNativeDelta = nativePayment ? coordinatorPayment : 0n;
  if (subscriptionLinkJuels !== expectedLinkDelta || subscriptionNativeWei !== expectedNativeDelta) {
    return {
      sample: x.sample,
      pull_id: x.pull_id,
      complete: false,
      reason: "Coordinator payment does not reconcile exactly with LINK/native subscription balance deltas; isolate unrelated subscription activity.",
      coordinator_payment: coordinatorPayment.toString(),
      native_payment: nativePayment,
      observed_link_delta_juels: subscriptionLinkJuels.toString(),
      observed_native_delta_wei: subscriptionNativeWei.toString(),
    };
  }
  const requestNetworkEth = Number(requestWei) / 1e18;
  const fulfillmentReceiptNetworkEthInformationalOnly = Number(fulfillmentReceiptWei) / 1e18;
  const link = nativePayment ? 0 : Number(coordinatorPayment) / 1e18;
  const nativeSubscriptionEth = nativePayment ? Number(coordinatorPayment) / 1e18 : 0;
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
    coordinator_payment: coordinatorPayment.toString(),
    coordinator_native_payment: nativePayment,
    coordinator_payment_reconciles_to_subscription_delta: true,
    observed_subscription_link_delta_juels: subscriptionLinkJuels.toString(),
    observed_subscription_native_delta_wei: subscriptionNativeWei.toString(),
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
    "The request transaction is paid by the relayer and is added directly (gasUsed × effectiveGasPrice + Base L1 fee).",
    "The coordinator RandomWordsFulfilled.payment field is used as the actual subscription VRF charge and must match the observed LINK or native balance delta exactly.",
    "The fulfillment transaction receipt is retained as an oracle/operator network-cost audit record and is not added again to the consumer's cost; the subscription charge already represents the VRF service billing.",
    "If request or fulfillment receipt L1 fee fields, coordinator billing event fields, or subscription deltas are unavailable or do not reconcile, that sample is marked incomplete rather than assuming zero or inventing an allocation.",
    "Native and LINK subscription balances may have tiny rounding/display differences; raw integer units are retained in the source batch file."
  ]
};
const outputPath = process.env.VRF_COST_OUTPUT || "vrf-cost-analysis.json";
fs.writeFileSync(outputPath, JSON.stringify(result, null, 2));
console.log(JSON.stringify(result, null, 2));
