<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cloze_pilot_targets', fn (Blueprint $table) => $table->string('word_reading', 255)->nullable());
        Schema::create('cloze_conversion_plans', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('input_hash', 64);
            $table->json('input');
            $table->json('before_cards');
            $table->foreignUlid('target_id')->nullable()->constrained('cloze_pilot_targets')->nullOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloze_conversion_plans');
        Schema::table('cloze_pilot_targets', fn (Blueprint $table) => $table->dropColumn('word_reading'));
    }
};
