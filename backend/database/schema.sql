-- Blockchain Gacha Prototype - MySQL 8+ schema
-- Version: 1.0 (Hybrid architecture)
-- Monetary values are integer IDR. Never use FLOAT/DOUBLE for money.

CREATE DATABASE IF NOT EXISTS blockchain_gacha
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE blockchain_gacha;

CREATE TABLE users (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  public_id CHAR(36) NOT NULL,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL,
  password VARCHAR(255) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'ACTIVE',
  email_verified_at TIMESTAMP NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_public_id (public_id),
  UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB;

CREATE TABLE user_signers (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  chain_id BIGINT UNSIGNED NOT NULL,
  signer_address CHAR(42) NOT NULL,
  auth_method VARCHAR(32) NOT NULL DEFAULT 'TEST_EOA',
  is_primary BOOLEAN NOT NULL DEFAULT TRUE,
  verified_at TIMESTAMP NULL,
  created_at TIMESTAMP NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_signer_chain_address (chain_id, signer_address),
  KEY ix_signers_user (user_id),
  CONSTRAINT fk_signers_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE machines (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  machine_code VARCHAR(64) NOT NULL,
  name VARCHAR(120) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'ACTIVE',
  device_key_hash CHAR(64) NOT NULL,
  last_seen_at TIMESTAMP NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_machine_code (machine_code)
) ENGINE=InnoDB;

CREATE TABLE machine_sessions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  machine_id BIGINT UNSIGNED NOT NULL,
  nonce CHAR(66) NOT NULL,
  nonce_hash CHAR(64) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'ISSUED',
  expires_at TIMESTAMP NOT NULL,
  claimed_by_user_id BIGINT UNSIGNED NULL,
  claimed_pull_id CHAR(66) NULL,
  created_at TIMESTAMP NULL,
  used_at TIMESTAMP NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_machine_session_nonce_hash (nonce_hash),
  KEY ix_machine_session_active (machine_id, status, expires_at),
  CONSTRAINT fk_machine_sessions_machine FOREIGN KEY (machine_id) REFERENCES machines(id),
  CONSTRAINT fk_machine_sessions_user FOREIGN KEY (claimed_by_user_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE wallets (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id BIGINT UNSIGNED NOT NULL,
  currency CHAR(3) NOT NULL DEFAULT 'IDR',
  available_balance BIGINT UNSIGNED NOT NULL DEFAULT 0,
  reserved_balance BIGINT UNSIGNED NOT NULL DEFAULT 0,
  version BIGINT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_wallet_user_currency (user_id, currency),
  CONSTRAINT fk_wallets_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT chk_wallet_balances_nonnegative CHECK (available_balance >= 0 AND reserved_balance >= 0)
) ENGINE=InnoDB;

CREATE TABLE payment_orders (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id VARCHAR(64) NOT NULL,
  idempotency_key VARCHAR(100) NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  wallet_id BIGINT UNSIGNED NOT NULL,
  provider VARCHAR(30) NOT NULL DEFAULT 'MIDTRANS',
  payment_method VARCHAR(20) NOT NULL,
  bank_code VARCHAR(20) NULL,
  amount BIGINT UNSIGNED NOT NULL,
  currency CHAR(3) NOT NULL DEFAULT 'IDR',
  local_status VARCHAR(24) NOT NULL DEFAULT 'CREATED',
  provider_status VARCHAR(40) NULL,
  provider_transaction_id VARCHAR(100) NULL,
  payment_details_encrypted LONGTEXT NULL,
  expires_at TIMESTAMP NULL,
  paid_at TIMESTAMP NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_payment_order_id (order_id),
  UNIQUE KEY uq_payment_idempotency (user_id, idempotency_key),
  KEY ix_payment_user_created (user_id, created_at),
  KEY ix_payment_provider_tx (provider, provider_transaction_id),
  CONSTRAINT fk_payment_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_payment_wallet FOREIGN KEY (wallet_id) REFERENCES wallets(id),
  CONSTRAINT chk_payment_amount_positive CHECK (amount > 0)
) ENGINE=InnoDB;

CREATE TABLE payment_webhook_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider VARCHAR(30) NOT NULL,
  event_fingerprint CHAR(64) NOT NULL,
  order_id VARCHAR(64) NOT NULL,
  provider_transaction_id VARCHAR(100) NULL,
  transaction_status VARCHAR(40) NULL,
  signature_valid BOOLEAN NOT NULL DEFAULT FALSE,
  status_api_verified BOOLEAN NOT NULL DEFAULT FALSE,
  processing_status VARCHAR(24) NOT NULL DEFAULT 'RECEIVED',
  sanitized_payload JSON NULL,
  received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_at TIMESTAMP NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_webhook_fingerprint (event_fingerprint),
  KEY ix_webhook_order (order_id)
) ENGINE=InnoDB;

CREATE TABLE wallet_ledger (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  wallet_id BIGINT UNSIGNED NOT NULL,
  entry_type VARCHAR(24) NOT NULL,
  reference_type VARCHAR(32) NOT NULL,
  reference_id VARCHAR(100) NOT NULL,
  amount BIGINT UNSIGNED NOT NULL,
  available_delta BIGINT NOT NULL DEFAULT 0,
  reserved_delta BIGINT NOT NULL DEFAULT 0,
  idempotency_key VARCHAR(120) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ledger_idempotency (idempotency_key),
  KEY ix_ledger_wallet_created (wallet_id, created_at),
  KEY ix_ledger_reference (reference_type, reference_id),
  CONSTRAINT fk_ledger_wallet FOREIGN KEY (wallet_id) REFERENCES wallets(id)
) ENGINE=InnoDB;

CREATE TABLE gacha_configs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  config_version BIGINT UNSIGNED NOT NULL,
  config_hash CHAR(66) NOT NULL,
  manifest_hash CHAR(66) NOT NULL,
  manifest_uri VARCHAR(500) NULL,
  manifest_canonical LONGTEXT NOT NULL,
  manifest_json JSON NOT NULL,
  total_weight BIGINT UNSIGNED NOT NULL,
  local_status VARCHAR(20) NOT NULL DEFAULT 'PROPOSED',
  proposal_tx_hash CHAR(66) NULL,
  activation_tx_hash CHAR(66) NULL,
  proposed_at TIMESTAMP NULL,
  activated_at TIMESTAMP NULL,
  created_at TIMESTAMP NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_config_version (config_version),
  UNIQUE KEY uq_config_hash (config_hash),
  CONSTRAINT chk_config_weight_positive CHECK (total_weight > 0)
) ENGINE=InnoDB;

CREATE TABLE pulls (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  pull_id CHAR(66) NOT NULL,
  client_request_id VARCHAR(100) NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  wallet_id BIGINT UNSIGNED NOT NULL,
  machine_id BIGINT UNSIGNED NOT NULL,
  machine_session_id BIGINT UNSIGNED NOT NULL,
  machine_nonce CHAR(66) NOT NULL,
  machine_nonce_hash CHAR(64) NOT NULL,
  config_version BIGINT UNSIGNED NOT NULL,
  price_idr BIGINT UNSIGNED NOT NULL,
  player_address CHAR(42) NOT NULL,
  status VARCHAR(24) NOT NULL DEFAULT 'PREPARED',
  player_signature TEXT NULL,
  backend_signature TEXT NULL,
  typed_data_hash CHAR(66) NULL,
  request_deadline TIMESTAMP NOT NULL,
  reserved_at TIMESTAMP NULL,
  submitted_at TIMESTAMP NULL,
  completed_at TIMESTAMP NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_pull_id (pull_id),
  UNIQUE KEY uq_pull_client_request (user_id, client_request_id),
  UNIQUE KEY uq_pull_machine_nonce (machine_nonce_hash),
  KEY ix_pull_user_created (user_id, created_at),
  KEY ix_pull_status_created (status, created_at),
  CONSTRAINT fk_pull_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_pull_wallet FOREIGN KEY (wallet_id) REFERENCES wallets(id),
  CONSTRAINT fk_pull_machine FOREIGN KEY (machine_id) REFERENCES machines(id),
  CONSTRAINT fk_pull_machine_session FOREIGN KEY (machine_session_id) REFERENCES machine_sessions(id),
  CONSTRAINT fk_pull_config_version FOREIGN KEY (config_version) REFERENCES gacha_configs(config_version),
  CONSTRAINT chk_pull_price_positive CHECK (price_idr > 0)
) ENGINE=InnoDB;

CREATE TABLE draw_records (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  pull_id CHAR(66) NOT NULL,
  chain_id BIGINT UNSIGNED NOT NULL,
  contract_address CHAR(42) NOT NULL,
  vrf_request_id VARCHAR(78) NULL,
  config_version BIGINT UNSIGNED NOT NULL,
  config_hash CHAR(66) NOT NULL,
  request_tx_hash CHAR(66) NULL,
  fulfillment_tx_hash CHAR(66) NULL,
  request_block_number BIGINT UNSIGNED NULL,
  fulfillment_block_number BIGINT UNSIGNED NULL,
  random_word_hex CHAR(66) NULL,
  prize_id VARCHAR(100) NULL,
  draw_status VARCHAR(20) NOT NULL DEFAULT 'PENDING',
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_draw_pull (pull_id),
  UNIQUE KEY uq_draw_vrf_request (vrf_request_id),
  KEY ix_draw_chain_tx (chain_id, request_tx_hash),
  CONSTRAINT fk_draw_pull FOREIGN KEY (pull_id) REFERENCES pulls(pull_id)
) ENGINE=InnoDB;

CREATE TABLE dispense_jobs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  pull_id CHAR(66) NOT NULL,
  dispense_id CHAR(66) NOT NULL,
  machine_id BIGINT UNSIGNED NOT NULL,
  prize_id VARCHAR(100) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'PREPARED',
  attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
  last_command_at TIMESTAMP NULL,
  device_confirmed_at TIMESTAMP NULL,
  sensor_result VARCHAR(24) NULL,
  last_device_message JSON NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_dispense_pull (pull_id),
  UNIQUE KEY uq_dispense_id (dispense_id),
  KEY ix_dispense_machine_status (machine_id, status),
  CONSTRAINT fk_dispense_pull FOREIGN KEY (pull_id) REFERENCES pulls(pull_id),
  CONSTRAINT fk_dispense_machine FOREIGN KEY (machine_id) REFERENCES machines(id)
) ENGINE=InnoDB;

CREATE TABLE refunds (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  pull_id CHAR(66) NOT NULL,
  wallet_ledger_id BIGINT UNSIGNED NULL,
  amount BIGINT UNSIGNED NOT NULL,
  reason_code VARCHAR(40) NOT NULL,
  reason_hash CHAR(66) NOT NULL,
  ledger_entry_hash CHAR(66) NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'PENDING_AUDIT',
  onchain_tx_hash CHAR(66) NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_refund_pull (pull_id),
  CONSTRAINT fk_refund_pull FOREIGN KEY (pull_id) REFERENCES pulls(pull_id),
  CONSTRAINT fk_refund_ledger FOREIGN KEY (wallet_ledger_id) REFERENCES wallet_ledger(id)
) ENGINE=InnoDB;

CREATE TABLE chain_transactions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  chain_id BIGINT UNSIGNED NOT NULL,
  purpose VARCHAR(32) NOT NULL,
  pull_id CHAR(66) NULL,
  contract_address CHAR(42) NOT NULL,
  tx_hash CHAR(66) NULL,
  tx_nonce BIGINT UNSIGNED NULL,
  tx_status VARCHAR(20) NOT NULL DEFAULT 'QUEUED',
  gas_used BIGINT UNSIGNED NULL,
  effective_gas_price VARCHAR(80) NULL,
  block_number BIGINT UNSIGNED NULL,
  error_message TEXT NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_chain_tx_hash (chain_id, tx_hash),
  KEY ix_chain_tx_pull (pull_id, purpose),
  CONSTRAINT fk_chain_tx_pull FOREIGN KEY (pull_id) REFERENCES pulls(pull_id)
) ENGINE=InnoDB;

CREATE TABLE outbox_messages (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  deduplication_key VARCHAR(140) NOT NULL,
  aggregate_type VARCHAR(32) NOT NULL,
  aggregate_id VARCHAR(100) NOT NULL,
  event_type VARCHAR(48) NOT NULL,
  payload JSON NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'PENDING',
  attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
  available_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_at TIMESTAMP NULL,
  last_error TEXT NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_outbox_dedupe (deduplication_key),
  KEY ix_outbox_ready (status, available_at)
) ENGINE=InnoDB;

-- Wallet invariants enforced by application transactions:
-- 1) available_balance >= 0 and reserved_balance >= 0.
-- 2) Every balance mutation inserts exactly one wallet_ledger row.
-- 3) TOPUP_CREDIT: available_delta = +amount, reserved_delta = 0.
-- 4) PULL_RESERVE: available_delta = -amount, reserved_delta = +amount.
-- 5) PULL_SETTLE: available_delta = 0, reserved_delta = -amount.
-- 6) PULL_REFUND: available_delta = +amount, reserved_delta = -amount.
-- 7) PULL_RELEASE (cancel before draw): available_delta = +amount, reserved_delta = -amount.
-- 8) Unique idempotency_key prevents duplicate ledger application.
