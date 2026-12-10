<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('signer_challenges')) {
            Schema::create('signer_challenges', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users');
                $table->unsignedBigInteger('chain_id');
                $table->char('signer_address', 42);
                $table->char('nonce', 34)->unique('uq_signer_challenge_nonce');
                $table->text('message');
                $table->timestamp('expires_at');
                $table->timestamp('consumed_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'chain_id', 'signer_address'], 'ix_signer_challenge_lookup');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('signer_challenges');
    }
};
