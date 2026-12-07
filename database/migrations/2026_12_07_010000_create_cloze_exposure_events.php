<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloze_exposure_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('target_id')->constrained('cloze_pilot_targets')->cascadeOnDelete();
            $table->foreignUlid('card_id')->constrained('cards')->cascadeOnDelete();
            // No attempt FK: record exposure before saving a new attempt, and retain it after undo.
            $table->ulid('attempt_id')->index();
            $table->ulid('context_id')->nullable();
            $table->unsignedInteger('context_revision')->nullable();
            $table->string('kind', 24);
            $table->timestamp('occurred_at', 3);
            $table->timestamp('separation_until', 3)->nullable();
            $table->string('study_time_zone', 100);
            $table->boolean('practice');
            $table->timestamp('created_at', 3);
            $table->index(['target_id', 'occurred_at'], 'cloze_exposure_target_time');
        });
        // Older attempts retained only their latest exposure. Preserve that known fact;
        // do not manufacture earlier prompt/audio events from an aggregate timestamp.
        DB::table('cloze_exposure_events')->insertUsing([
            'id', 'target_id', 'card_id', 'attempt_id', 'context_id', 'context_revision', 'kind',
            'occurred_at', 'separation_until', 'study_time_zone', 'practice', 'created_at',
        ], DB::table('cloze_pilot_attempts as a')->join('cloze_pilot_targets as t', 't.id', '=', 'a.target_id')
            ->selectRaw("a.id, a.target_id, a.card_id, a.id, a.context_id, a.context_revision, 'legacy', a.exposed_at, a.separation_until, COALESCE(a.study_time_zone, t.time_zone), a.practice, COALESCE(a.created_at, a.exposed_at)"));
        Schema::table('cloze_pilot_attempts', function (Blueprint $table): void {
            $table->string('activity_identity', 64)->nullable();
            $table->timestamp('shown_at', 3)->nullable()->change();
            $table->timestamp('previous_family_exposed_at', 3)->nullable()->change();
            $table->timestamp('separation_until', 3)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('cloze_pilot_attempts', function (Blueprint $table): void {
            $table->dropColumn('activity_identity');
            $table->timestamp('shown_at')->nullable()->change();
            $table->timestamp('previous_family_exposed_at')->nullable()->change();
            $table->timestamp('separation_until')->nullable()->change();
        });
        Schema::dropIfExists('cloze_exposure_events');
    }
};
