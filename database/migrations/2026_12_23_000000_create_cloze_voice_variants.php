<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloze_voice_variants', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('context_id')->constrained('cloze_pilot_contexts')->cascadeOnDelete();
            $table->foreignUlid('base_audio_id')->constrained('media_assets')->cascadeOnDelete();
            $table->string('voice_id', 100);
            $table->foreignUlid('media_asset_id')->nullable()->constrained('media_assets')->nullOnDelete();
            $table->timestamps();
            $table->unique(['context_id', 'base_audio_id', 'voice_id'], 'cloze_voice_per_recording');
            $table->index('base_audio_id');
            $table->index('media_asset_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloze_voice_variants');
    }
};
