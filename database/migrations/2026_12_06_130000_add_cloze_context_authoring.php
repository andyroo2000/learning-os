<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cloze_pilot_contexts', function (Blueprint $table): void {
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedInteger('editor_version')->default(0);
            $table->json('draft')->nullable();
            $table->json('published_content')->nullable();
            $table->timestamp('removed_at')->nullable();
        });
        Schema::table('cloze_pilot_attempts', function (Blueprint $table): void {
            $table->unsignedInteger('context_revision')->nullable();
        });
        Schema::create('cloze_context_revisions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('context_id')->constrained('cloze_pilot_contexts')->cascadeOnDelete();
            $table->unsignedInteger('revision');
            $table->json('content')->nullable();
            $table->json('bundle');
            $table->timestamp('created_at');
            $table->unique(['context_id', 'revision']);
        });

    }

    public function down(): void
    {
        Schema::dropIfExists('cloze_context_revisions');
        Schema::table('cloze_pilot_attempts', fn (Blueprint $table) => $table->dropColumn('context_revision'));
        Schema::table('cloze_pilot_contexts', fn (Blueprint $table) => $table->dropColumn([
            'revision', 'editor_version', 'draft', 'published_content', 'removed_at',
        ]));
    }
};
