<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloze_context_generations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('target_id')->constrained('cloze_pilot_targets')->cascadeOnDelete();
            $table->foreignUlid('context_id')->constrained('cloze_pilot_contexts')->cascadeOnDelete();
            $table->unsignedInteger('editor_version');
            $table->string('kind', 16);
            $table->string('status', 16)->default('queued');
            $table->json('input');
            $table->json('result')->nullable();
            $table->string('error')->nullable();
            $table->timestamps();
            $table->index(['context_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloze_context_generations');
    }
};
