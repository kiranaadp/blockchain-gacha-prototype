<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ensures the remaining schema.sql tables exist when running in fresh/SQLite test databases
     * while preserving tables already imported into MySQL/MariaDB via schema.sql.
     */
    public function up(): void
    {
        if (! Schema::hasTable('user_signers')) {
            Schema::create('user_signers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users');
                $table->unsignedBigInteger('chain_id');
                $table->char('signer_address', 42);
                $table->string('auth_method', 32)->default('TEST_EOA');
                $table->boolean('is_primary')->default(true);
                $table->timestamp('verified_at')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->unique(['chain_id', 'signer_address'], 'uq_signer_chain_address');
                $table->index('user_id', 'ix_signers_user');
            });
        }

        if (! Schema::hasTable('machines')) {
            Schema::create('machines', function (Blueprint $table) {
                $table->id();
                $table->string('machine_code', 64)->unique('uq_machine_code');
                $table->string('name', 120);
                $table->string('status', 20)->default('ACTIVE');
                $table->char('device_key_hash', 64);
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('machine_sessions')) {
            Schema::create('machine_sessions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('machine_id')->constrained('machines');
                $table->char('nonce', 66);
                $table->char('nonce_hash', 64)->unique('uq_machine_session_nonce_hash');
                $table->string('status', 20)->default('ISSUED');
                $table->timestamp('expires_at');
                $table->foreignId('claimed_by_user_id')->nullable()->constrained('users');
                $table->char('claimed_pull_id', 66)->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('used_at')->nullable();

                $table->index(['machine_id', 'status', 'expires_at'], 'ix_machine_session_active');
            });
        }

        if (! Schema::hasTable('wallets')) {
            Schema::create('wallets', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users');
                $table->char('currency', 3)->default('IDR');
                $table->unsignedBigInteger('available_balance')->default(0);
                $table->unsignedBigInteger('reserved_balance')->default(0);
                $table->unsignedBigInteger('version')->default(0);
                $table->timestamps();

                $table->unique(['user_id', 'currency'], 'uq_wallet_user_currency');
            });
        }

        if (! Schema::hasTable('payment_orders')) {
            Schema::create('payment_orders', function (Blueprint $table) {
                $table->id();
                $table->string('order_id', 64)->unique('uq_payment_order_id');
                $table->string('idempotency_key', 100);
                $table->foreignId('user_id')->constrained('users');
                $table->foreignId('wallet_id')->constrained('wallets');
                $table->string('provider', 30)->default('MIDTRANS');
                $table->string('payment_method', 20);
                $table->string('bank_code', 20)->nullable();
                $table->unsignedBigInteger('amount');
                $table->char('currency', 3)->default('IDR');
                $table->string('local_status', 24)->default('CREATED');
                $table->string('provider_status', 40)->nullable();
                $table->string('provider_transaction_id', 100)->nullable();
                $table->longText('payment_details_encrypted')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'idempotency_key'], 'uq_payment_idempotency');
                $table->index(['user_id', 'created_at'], 'ix_payment_user_created');
                $table->index(['provider', 'provider_transaction_id'], 'ix_payment_provider_tx');
            });
        }

        if (! Schema::hasTable('payment_webhook_events')) {
            Schema::create('payment_webhook_events', function (Blueprint $table) {
                $table->id();
                $table->string('provider', 30);
                $table->char('event_fingerprint', 64)->unique('uq_webhook_fingerprint');
                $table->string('order_id', 64)->index('ix_webhook_order');
                $table->string('provider_transaction_id', 100)->nullable();
                $table->string('transaction_status', 40)->nullable();
                $table->boolean('signature_valid')->default(false);
                $table->boolean('status_api_verified')->default(false);
                $table->string('processing_status', 24)->default('RECEIVED');
                $table->json('sanitized_payload')->nullable();
                $table->timestamp('received_at')->useCurrent();
                $table->timestamp('processed_at')->nullable();
            });
        }

        if (! Schema::hasTable('wallet_ledger')) {
            Schema::create('wallet_ledger', function (Blueprint $table) {
                $table->id();
                $table->foreignId('wallet_id')->constrained('wallets');
                $table->string('entry_type', 24);
                $table->string('reference_type', 32);
                $table->string('reference_id', 100);
                $table->unsignedBigInteger('amount');
                $table->bigInteger('available_delta')->default(0);
                $table->bigInteger('reserved_delta')->default(0);
                $table->string('idempotency_key', 120)->unique('uq_ledger_idempotency');
                $table->timestamp('created_at')->useCurrent();

                $table->index(['wallet_id', 'created_at'], 'ix_ledger_wallet_created');
                $table->index(['reference_type', 'reference_id'], 'ix_ledger_reference');
            });
        }

        if (! Schema::hasTable('gacha_configs')) {
            Schema::create('gacha_configs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('config_version')->unique('uq_config_version');
                $table->char('config_hash', 66)->unique('uq_config_hash');
                $table->char('manifest_hash', 66);
                $table->string('manifest_uri', 500)->nullable();
                $table->longText('manifest_canonical');
                $table->json('manifest_json');
                $table->unsignedBigInteger('total_weight');
                $table->string('local_status', 20)->default('PROPOSED');
                $table->char('proposal_tx_hash', 66)->nullable();
                $table->char('activation_tx_hash', 66)->nullable();
                $table->timestamp('proposed_at')->nullable();
                $table->timestamp('activated_at')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        if (! Schema::hasTable('pulls')) {
            Schema::create('pulls', function (Blueprint $table) {
                $table->id();
                $table->char('pull_id', 66)->unique('uq_pull_id');
                $table->string('client_request_id', 100);
                $table->foreignId('user_id')->constrained('users');
                $table->foreignId('wallet_id')->constrained('wallets');
                $table->foreignId('machine_id')->constrained('machines');
                $table->foreignId('machine_session_id')->constrained('machine_sessions');
                $table->char('machine_nonce', 66);
                $table->char('machine_nonce_hash', 64)->unique('uq_pull_machine_nonce');
                $table->unsignedBigInteger('config_version');
                $table->unsignedBigInteger('price_idr');
                $table->char('player_address', 42);
                $table->string('status', 24)->default('PREPARED');
                $table->text('player_signature')->nullable();
                $table->text('backend_signature')->nullable();
                $table->char('typed_data_hash', 66)->nullable();
                $table->timestamp('request_deadline');
                $table->timestamp('reserved_at')->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'client_request_id'], 'uq_pull_client_request');
                $table->index(['user_id', 'created_at'], 'ix_pull_user_created');
                $table->index(['status', 'created_at'], 'ix_pull_status_created');
                $table->foreign('config_version', 'fk_pull_config_version')
                    ->references('config_version')
                    ->on('gacha_configs');
            });
        }

        if (! Schema::hasTable('draw_records')) {
            Schema::create('draw_records', function (Blueprint $table) {
                $table->id();
                $table->char('pull_id', 66)->unique('uq_draw_pull');
                $table->unsignedBigInteger('chain_id');
                $table->char('contract_address', 42);
                $table->string('vrf_request_id', 78)->nullable()->unique('uq_draw_vrf_request');
                $table->unsignedBigInteger('config_version');
                $table->char('config_hash', 66);
                $table->char('request_tx_hash', 66)->nullable();
                $table->char('fulfillment_tx_hash', 66)->nullable();
                $table->unsignedBigInteger('request_block_number')->nullable();
                $table->unsignedBigInteger('fulfillment_block_number')->nullable();
                $table->char('random_word_hex', 66)->nullable();
                $table->string('prize_id', 100)->nullable();
                $table->string('draw_status', 20)->default('PENDING');
                $table->timestamps();

                $table->index(['chain_id', 'request_tx_hash'], 'ix_draw_chain_tx');
                $table->foreign('pull_id', 'fk_draw_pull')
                    ->references('pull_id')
                    ->on('pulls');
            });
        }

        if (! Schema::hasTable('dispense_jobs')) {
            Schema::create('dispense_jobs', function (Blueprint $table) {
                $table->id();
                $table->char('pull_id', 66)->unique('uq_dispense_pull');
                $table->char('dispense_id', 66)->unique('uq_dispense_id');
                $table->foreignId('machine_id')->constrained('machines');
                $table->string('prize_id', 100);
                $table->string('status', 20)->default('PREPARED');
                $table->unsignedInteger('attempt_count')->default(0);
                $table->timestamp('last_command_at')->nullable();
                $table->timestamp('device_confirmed_at')->nullable();
                $table->string('sensor_result', 24)->nullable();
                $table->json('last_device_message')->nullable();
                $table->timestamps();

                $table->index(['machine_id', 'status'], 'ix_dispense_machine_status');
                $table->foreign('pull_id', 'fk_dispense_pull')
                    ->references('pull_id')
                    ->on('pulls');
            });
        }

        if (! Schema::hasTable('refunds')) {
            Schema::create('refunds', function (Blueprint $table) {
                $table->id();
                $table->char('pull_id', 66)->unique('uq_refund_pull');
                $table->foreignId('wallet_ledger_id')->nullable()->constrained('wallet_ledger');
                $table->unsignedBigInteger('amount');
                $table->string('reason_code', 40);
                $table->char('reason_hash', 66);
                $table->char('ledger_entry_hash', 66);
                $table->string('status', 20)->default('PENDING_AUDIT');
                $table->char('onchain_tx_hash', 66)->nullable();
                $table->timestamps();

                $table->foreign('pull_id', 'fk_refund_pull')
                    ->references('pull_id')
                    ->on('pulls');
            });
        }

        if (! Schema::hasTable('chain_transactions')) {
            Schema::create('chain_transactions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('chain_id');
                $table->string('purpose', 32);
                $table->char('pull_id', 66)->nullable();
                $table->char('contract_address', 42);
                $table->char('tx_hash', 66)->nullable();
                $table->unsignedBigInteger('tx_nonce')->nullable();
                $table->string('tx_status', 20)->default('QUEUED');
                $table->unsignedBigInteger('gas_used')->nullable();
                $table->string('effective_gas_price', 80)->nullable();
                $table->unsignedBigInteger('block_number')->nullable();
                $table->text('error_message')->nullable();
                $table->timestamps();

                $table->unique(['chain_id', 'tx_hash'], 'uq_chain_tx_hash');
                $table->index(['pull_id', 'purpose'], 'ix_chain_tx_pull');
                $table->foreign('pull_id', 'fk_chain_tx_pull')
                    ->references('pull_id')
                    ->on('pulls');
            });
        }

        if (! Schema::hasTable('outbox_messages')) {
            Schema::create('outbox_messages', function (Blueprint $table) {
                $table->id();
                $table->string('deduplication_key', 140)->unique('uq_outbox_dedupe');
                $table->string('aggregate_type', 32);
                $table->string('aggregate_id', 100);
                $table->string('event_type', 48);
                $table->json('payload');
                $table->string('status', 20)->default('PENDING');
                $table->unsignedInteger('attempt_count')->default(0);
                $table->timestamp('available_at')->useCurrent();
                $table->timestamp('processed_at')->nullable();
                $table->text('last_error')->nullable();
                $table->timestamps();

                $table->index(['status', 'available_at'], 'ix_outbox_ready');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('outbox_messages');
        Schema::dropIfExists('chain_transactions');
        Schema::dropIfExists('refunds');
        Schema::dropIfExists('dispense_jobs');
        Schema::dropIfExists('draw_records');
        Schema::dropIfExists('pulls');
        Schema::dropIfExists('gacha_configs');
        Schema::dropIfExists('wallet_ledger');
        Schema::dropIfExists('payment_webhook_events');
        Schema::dropIfExists('payment_orders');
        Schema::dropIfExists('wallets');
        Schema::dropIfExists('machine_sessions');
        Schema::dropIfExists('machines');
        Schema::dropIfExists('user_signers');
    }
};
