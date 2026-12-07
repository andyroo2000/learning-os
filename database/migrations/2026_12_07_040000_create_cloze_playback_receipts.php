<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloze_playback_receipts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('target_id')->constrained('cloze_pilot_targets')->cascadeOnDelete();
            $table->index('target_id');
            $table->foreignUlid('attempt_id')->constrained('cloze_pilot_attempts')->cascadeOnDelete();
            $table->index('attempt_id');
            $table->json('input');
            $table->json('outcome');
            $table->timestamp('created_at', 3);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloze_playback_receipts');
    }
};
