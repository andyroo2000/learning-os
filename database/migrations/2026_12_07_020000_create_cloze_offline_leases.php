<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloze_offline_leases', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('target_id')->constrained('cloze_pilot_targets')->cascadeOnDelete();
            $table->json('snapshot');
            $table->timestamp('issued_at', 3);
            $table->timestamp('expires_at', 3);
            $table->index(['user_id', 'expires_at']);
        });
        Schema::table('cloze_pilot_attempts', function (Blueprint $table): void {
            $table->foreignUlid('offline_lease_id')->nullable()->constrained('cloze_offline_leases')->nullOnDelete();
            $table->index('offline_lease_id');
            $table->json('offline_input')->nullable();
            $table->json('reconciled_review')->nullable();
        });
        Schema::create('cloze_offline_receipts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('lease_id')->constrained('cloze_offline_leases')->cascadeOnDelete();
            $table->index('lease_id');
            $table->string('input_hash', 64);
            $table->json('input');
            $table->json('outcome');
            $table->timestamp('created_at', 3);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloze_offline_receipts');
        Schema::table('cloze_pilot_attempts', function (Blueprint $table): void {
            $table->dropForeign(['offline_lease_id']);
            $table->dropIndex(['offline_lease_id']);
            $table->dropColumn(['offline_lease_id', 'offline_input', 'reconciled_review']);
        });
        Schema::dropIfExists('cloze_offline_leases');
    }
};
