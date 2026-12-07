<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloze_pilot_targets', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('production_card_id')->unique()->constrained('cards')->cascadeOnDelete();
            $table->string('definition_hash', 64);
            $table->string('label');
            $table->string('sense');
            $table->string('time_zone', 100);
            $table->unsignedInteger('cycle')->default(0);
            $table->json('remaining_context_ids')->nullable();
            $table->ulid('last_context_id')->nullable();
            $table->timestamps();
        });
        Schema::table('cards', function (Blueprint $table): void {
            $table->foreignUlid('cloze_pilot_target_id')->nullable()->index()
                ->constrained('cloze_pilot_targets')->nullOnDelete();
        });
        Schema::create('cloze_pilot_contexts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('target_id')->constrained('cloze_pilot_targets')->cascadeOnDelete();
            // Each row is an immutable revision. Reporting changes only disabled_at.
            $table->json('bundle');
            $table->timestamp('disabled_at', 3)->nullable();
            $table->timestamps();
            $table->index(['target_id', 'disabled_at']);
        });
        Schema::create('cloze_pilot_attempts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('target_id')->constrained('cloze_pilot_targets')->cascadeOnDelete();
            $table->foreignUlid('card_id')->constrained('cards')->cascadeOnDelete();
            $table->foreignUlid('context_id')->nullable()->constrained('cloze_pilot_contexts')->nullOnDelete();
            $table->json('card_snapshot');
            $table->string('state_fingerprint', 64);
            $table->string('status', 24)->default('started');
            $table->string('grade', 8)->nullable();
            $table->timestamp('reviewed_at', 3)->nullable();
            $table->timestamp('exposed_at', 3);
            $table->timestamp('revealed_at', 3)->nullable();
            $table->timestamp('buried_until', 3)->nullable();
            // No FK to review events: undo must retain the exposure and frozen context.
            $table->timestamps();
            $table->index(['target_id', 'status']);
            $table->index(['target_id', 'card_id', 'exposed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloze_pilot_attempts');
        Schema::dropIfExists('cloze_pilot_contexts');
        Schema::table('cards', function (Blueprint $table): void {
            $table->dropForeign(['cloze_pilot_target_id']);
            $table->dropIndex(['cloze_pilot_target_id']);
            $table->dropColumn('cloze_pilot_target_id');
        });
        Schema::dropIfExists('cloze_pilot_targets');
    }
};
