import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import {
  createPublicClient,
  createWalletClient,
  decodeEventLog,
  hashTypedData,
  http,
  keccak256,
  recoverMessageAddress,
  recoverTypedDataAddress,
  stringToHex,
  toHex,
} from "viem";
import { privateKeyToAccount } from "viem/accounts";

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const ARTIFACT_PATH = path.resolve(
  __dirname,
  "../artifacts/contracts/GachaAuditDraw.sol/GachaAuditDraw.json",
);

const PULL_AUTHORIZATION_TYPES = {
  PullAuthorization: [
    { name: "pullId", type: "bytes32" },
    { name: "player", type: "address" },
    { name: "machineId", type: "bytes32" },
    { name: "machineNonce", type: "bytes32" },
    { name: "configVersion", type: "uint64" },
    { name: "priceIdr", type: "uint256" },
    { name: "deadline", type: "uint64" },
  ],
};

function loadAbi() {
  if (!fs.existsSync(ARTIFACT_PATH)) {
    throw new Error(`Compiled artifact not found at ${ARTIFACT_PATH}. Run hardhat build first.`);
  }
  const parsed = JSON.parse(fs.readFileSync(ARTIFACT_PATH, "utf8"));
  return parsed.abi;
}

function readStdinJson() {
  const raw = fs.readFileSync(0, "utf8").trim();
  if (!raw) {
    throw new Error("Expected JSON payload on stdin.");
  }
  return JSON.parse(raw);
}

function normalizeMachineId(machineCodeOrBytes32) {
  if (typeof machineCodeOrBytes32 === "string" && /^0x[0-9a-fA-F]{64}$/.test(machineCodeOrBytes32)) {
    return machineCodeOrBytes32.toLowerCase();
  }
  return keccak256(stringToHex(String(machineCodeOrBytes32)));
}

function buildDomain(chainId, contractAddress) {
  return {
    name: "GachaAuditDraw",
    version: "1",
    chainId: Number(chainId),
    verifyingContract: contractAddress,
  };
}

function buildMessage(auth) {
  return {
    pullId: auth.pullId,
    player: auth.player,
    machineId: normalizeMachineId(auth.machineId),
    machineNonce: auth.machineNonce,
    configVersion: BigInt(auth.configVersion),
    priceIdr: BigInt(auth.priceIdr),
    deadline: BigInt(auth.deadline),
  };
}

async function handleSignAuth(input) {
  const domain = buildDomain(input.chainId, input.contractAddress);
  const message = buildMessage(input.auth);
  const typedDataHash = hashTypedData({
    domain,
    types: PULL_AUTHORIZATION_TYPES,
    primaryType: "PullAuthorization",
    message,
  });

  let playerSignatureValid = null;
  let recoveredPlayer = null;
  let recoveryError = null;
  if (input.playerSignature) {
    try {
      recoveredPlayer = await recoverTypedDataAddress({
        domain,
        types: PULL_AUTHORIZATION_TYPES,
        primaryType: "PullAuthorization",
        message,
        signature: input.playerSignature,
      });
      playerSignatureValid =
        recoveredPlayer.toLowerCase() === String(message.player).toLowerCase();
    } catch (err) {
      playerSignatureValid = false;
      recoveryError = err instanceof Error ? err.message : String(err);
    }
  }

  let backendSignature = null;
  let backendSigner = null;
  if (input.backendSignerKey) {
    const account = privateKeyToAccount(input.backendSignerKey);
    backendSigner = account.address;
    backendSignature = await account.signTypedData({
      domain,
      types: PULL_AUTHORIZATION_TYPES,
      primaryType: "PullAuthorization",
      message,
    });
  }

  return {
    machine_id_bytes32: message.machineId,
    typed_data_hash: typedDataHash,
    player_signature_valid: playerSignatureValid,
    recovered_player: recoveredPlayer,
    recovery_error: recoveryError,
    backend_signer: backendSigner,
    backend_signature: backendSignature,
  };
}

function createClients(input, privateKey) {
  const transport = http(input.rpcUrl);
  const chain = {
    id: Number(input.chainId),
    name: `evm-${input.chainId}`,
    nativeCurrency: { name: "ETH", symbol: "ETH", decimals: 18 },
    rpcUrls: { default: { http: [input.rpcUrl] } },
  };
  const publicClient = createPublicClient({ chain, transport });
  const account = privateKey ? privateKeyToAccount(privateKey) : null;
  const walletClient = account
    ? createWalletClient({ account, chain, transport })
    : null;
  return { publicClient, walletClient, account };
}

async function handleSubmitDraw(input) {
  const abi = loadAbi();
  const { publicClient, walletClient, account } = createClients(
    input,
    input.relayerPrivateKey,
  );
  if (!walletClient || !account) {
    throw new Error("Missing relayerPrivateKey for submit-draw.");
  }

  const domain = buildDomain(input.chainId, input.contractAddress);
  const message = buildMessage(input.auth);

  // Pre-flight cryptographic check of both EIP-712 signatures before spending relayer gas.
  const recoveredPlayer = await recoverTypedDataAddress({
    domain,
    types: PULL_AUTHORIZATION_TYPES,
    primaryType: "PullAuthorization",
    message,
    signature: input.playerSignature,
  });
  if (recoveredPlayer.toLowerCase() !== String(message.player).toLowerCase()) {
    throw new Error(
      `Invalid player EIP-712 signature: recovered ${recoveredPlayer}, expected ${message.player}`,
    );
  }

  const recoveredBackend = await recoverTypedDataAddress({
    domain,
    types: PULL_AUTHORIZATION_TYPES,
    primaryType: "PullAuthorization",
    message,
    signature: input.backendSignature,
  });
  const backendSignerRole = await publicClient.readContract({
    address: input.contractAddress,
    abi,
    functionName: "BACKEND_SIGNER_ROLE",
  });
  const hasBackendRole = await publicClient.readContract({
    address: input.contractAddress,
    abi,
    functionName: "hasRole",
    args: [backendSignerRole, recoveredBackend],
  });
  if (!hasBackendRole) {
    throw new Error(
      `Backend signature signer ${recoveredBackend} does not hold BACKEND_SIGNER_ROLE on-chain.`,
    );
  }

  // Check on-chain state first to prevent duplicate draw submissions after crash recovery.
  const existingDraw = await publicClient.readContract({
    address: input.contractAddress,
    abi,
    functionName: "getDraw",
    args: [message.pullId],
  });

  if (Number(existingDraw.status) !== 0) {
    return {
      already_submitted: true,
      draw_status: Number(existingDraw.status),
      vrf_request_id: existingDraw.vrfRequestId.toString(),
      config_hash: existingDraw.configHash,
      tx_hash: null,
      block_number: null,
      gas_used: null,
      effective_gas_price: null,
    };
  }

  const txHash = await walletClient.writeContract({
    address: input.contractAddress,
    abi,
    functionName: "requestDraw",
    args: [message, input.playerSignature, input.backendSignature],
    account,
  });

  const receipt = await publicClient.waitForTransactionReceipt({ hash: txHash });

  let vrfRequestId = null;
  for (const log of receipt.logs) {
    if (log.address.toLowerCase() !== input.contractAddress.toLowerCase()) {
      continue;
    }
    try {
      const decoded = decodeEventLog({ abi, data: log.data, topics: log.topics });
      if (decoded.eventName === "DrawRequested") {
        vrfRequestId = decoded.args.requestId.toString();
        break;
      }
    } catch {
      // ignore non-matching event
    }
  }

  const drawAfter = await publicClient.readContract({
    address: input.contractAddress,
    abi,
    functionName: "getDraw",
    args: [message.pullId],
  });

  return {
    already_submitted: false,
    draw_status: Number(drawAfter.status),
    vrf_request_id: vrfRequestId ?? drawAfter.vrfRequestId.toString(),
    config_hash: drawAfter.configHash,
    tx_hash: txHash,
    block_number: Number(receipt.blockNumber),
    gas_used: Number(receipt.gasUsed),
    effective_gas_price: receipt.effectiveGasPrice?.toString() ?? null,
    tx_nonce: null,
  };
}

async function handleRecordRefund(input) {
  const abi = loadAbi();
  const { publicClient, walletClient, account } = createClients(
    input,
    input.refundAttestorKey,
  );
  if (!walletClient || !account) {
    throw new Error("Missing refundAttestorKey for record-refund.");
  }

  const existingRefund = await publicClient.readContract({
    address: input.contractAddress,
    abi,
    functionName: "getRefund",
    args: [input.pullId],
  });

  if (Number(existingRefund.recordedAt) !== 0) {
    return {
      already_recorded: true,
      tx_hash: null,
      block_number: null,
      gas_used: null,
      effective_gas_price: null,
    };
  }

  const txHash = await walletClient.writeContract({
    address: input.contractAddress,
    abi,
    functionName: "recordRefund",
    args: [
      input.pullId,
      BigInt(input.amountIdr),
      input.ledgerEntryHash,
      input.reasonHash,
    ],
    account,
  });

  const receipt = await publicClient.waitForTransactionReceipt({ hash: txHash });

  return {
    already_recorded: false,
    tx_hash: txHash,
    block_number: Number(receipt.blockNumber),
    gas_used: Number(receipt.gasUsed),
    effective_gas_price: receipt.effectiveGasPrice?.toString() ?? null,
  };
}

async function handleSyncDraw(input) {
  const abi = loadAbi();
  const { publicClient } = createClients(input, null);

  const [draw, minCancelDelay, latestBlock] = await Promise.all([
    publicClient.readContract({
      address: input.contractAddress,
      abi,
      functionName: "getDraw",
      args: [input.pullId],
    }),
    publicClient.readContract({
      address: input.contractAddress,
      abi,
      functionName: "minCancelDelay",
    }),
    publicClient.getBlock(),
  ]);

  const statusCode = Number(draw.status);
  const statusMap = ["NONE", "PENDING", "FULFILLED", "CANCELLED"];
  const drawStatus = statusMap[statusCode] ?? "NONE";

  let fulfillmentTxHash = null;
  let fulfillmentBlockNumber = null;

  if (drawStatus === "FULFILLED" && input.fromBlock !== undefined && input.fromBlock !== null) {
    const events = await publicClient.getContractEvents({
      address: input.contractAddress,
      abi,
      eventName: "DrawFulfilled",
      args: { pullId: input.pullId },
      fromBlock: BigInt(input.fromBlock),
      strict: true,
    });
    if (events.length > 0) {
      fulfillmentTxHash = events[0].transactionHash;
      fulfillmentBlockNumber = Number(events[0].blockNumber);
    }
  }

  return {
    draw_status: drawStatus,
    vrf_request_id: draw.vrfRequestId.toString(),
    config_version: Number(draw.configVersion),
    config_hash: draw.configHash,
    requested_at: Number(draw.requestedAt),
    min_cancel_delay: Number(minCancelDelay),
    block_timestamp: Number(latestBlock.timestamp),
    random_word_hex: statusCode === 2 ? toHex(draw.randomWord, { size: 32 }) : null,
    prize_id: statusCode === 2 ? draw.prizeId : null,
    fulfillment_tx_hash: fulfillmentTxHash,
    fulfillment_block_number: fulfillmentBlockNumber,
  };
}

async function handleCancelDraw(input) {
  const abi = loadAbi();
  const { publicClient, walletClient, account } = createClients(
    input,
    input.operatorPrivateKey,
  );
  if (!walletClient || !account) {
    throw new Error("Missing operatorPrivateKey for cancel-draw.");
  }

  const draw = await publicClient.readContract({
    address: input.contractAddress,
    abi,
    functionName: "getDraw",
    args: [input.pullId],
  });

  const statusCode = Number(draw.status);
  if (statusCode === 3) {
    return {
      already_cancelled: true,
      draw_status: 3,
      tx_hash: null,
      block_number: null,
      gas_used: null,
      effective_gas_price: null,
    };
  }
  if (statusCode !== 1) {
    return {
      already_cancelled: false,
      draw_status: statusCode,
      tx_hash: null,
      block_number: null,
      gas_used: null,
      effective_gas_price: null,
    };
  }

  const txHash = await walletClient.writeContract({
    address: input.contractAddress,
    abi,
    functionName: "cancelPendingDraw",
    args: [input.pullId, input.reasonHash],
    account,
  });

  const receipt = await publicClient.waitForTransactionReceipt({ hash: txHash });

  return {
    already_cancelled: false,
    draw_status: 3,
    tx_hash: txHash,
    block_number: Number(receipt.blockNumber),
    gas_used: Number(receipt.gasUsed),
    effective_gas_price: receipt.effectiveGasPrice?.toString() ?? null,
  };
}

async function handleVerifyPersonalSign(input) {
  let valid = false;
  let recoveredAddress = null;
  let recoveryError = null;
  try {
    recoveredAddress = await recoverMessageAddress({
      message: String(input.message ?? ""),
      signature: input.signature,
    });
    valid =
      recoveredAddress.toLowerCase() === String(input.expectedAddress ?? "").toLowerCase();
  } catch (err) {
    valid = false;
    recoveryError = err instanceof Error ? err.message : String(err);
  }

  return {
    valid,
    recovered_address: recoveredAddress,
    recovery_error: recoveryError,
  };
}

async function handleSignPersonal(input) {
  const account = privateKeyToAccount(input.privateKey);
  const signature = await account.signMessage({
    message: String(input.message ?? ""),
  });
  return {
    address: account.address,
    signature,
  };
}

const command = process.argv[2];
const input = readStdinJson();

let result;
switch (command) {
  case "sign-auth":
    result = await handleSignAuth(input);
    break;
  case "submit-draw":
    result = await handleSubmitDraw(input);
    break;
  case "record-refund":
    result = await handleRecordRefund(input);
    break;
  case "sync-draw":
    result = await handleSyncDraw(input);
    break;
  case "cancel-draw":
    result = await handleCancelDraw(input);
    break;
  case "verify-personal-sign":
    result = await handleVerifyPersonalSign(input);
    break;
  case "sign-personal":
    result = await handleSignPersonal(input);
    break;
  default:
    throw new Error(`Unknown relayer-cli command: ${command}`);
}

process.stdout.write(JSON.stringify(result) + "\n");
