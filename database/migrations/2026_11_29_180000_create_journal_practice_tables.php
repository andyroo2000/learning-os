<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journal_practice_sessions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('entry_id')->constrained('journal_entries')->cascadeOnDelete();
            $table->foreignUlid('analysis_id')->unique()->constrained('journal_analyses')->cascadeOnDelete();
            $table->json('source');
            $table->json('state');
            $table->unsignedInteger('version')->default(1);
            $table->uuid('pending_id')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'entry_id']);
        });
        Schema::create('journal_practice_operations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUlid('session_id')->constrained('journal_practice_sessions')->cascadeOnDelete();
            $table->json('input');
            $table->string('stage', 20);
            $table->string('status', 20)->default('queued');
            $table->json('draft')->nullable();
            $table->text('error')->nullable();
            $table->unsignedTinyInteger('repairs')->default(0);
            $table->unsignedInteger('attempt')->default(1);
            $table->timestamps();
            $table->index(['session_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_practice_operations');
        Schema::dropIfExists('journal_practice_sessions');
    }
};
