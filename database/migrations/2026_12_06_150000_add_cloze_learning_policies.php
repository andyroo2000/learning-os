<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cloze_pilot_targets', function (Blueprint $table): void {
            $table->json('policy_settings')->nullable();
            $table->json('policy_state')->nullable();
            $table->unsignedInteger('policy_version')->default(0);
            $table->timestamp('production_activated_at')->nullable();
        });
        Schema::table('cloze_pilot_contexts', fn (Blueprint $table) => $table->unsignedInteger('evidence_version')->default(1));
        Schema::table('cloze_pilot_attempts', function (Blueprint $table): void {
            $table->unsignedInteger('evidence_version')->nullable();
            $table->string('study_day', 10)->nullable();
            $table->string('study_time_zone', 64)->nullable();
            $table->timestamp('previous_family_exposed_at')->nullable();
            $table->timestamp('shown_at')->nullable();
            $table->timestamp('separation_until')->nullable();
            $table->boolean('primed')->default(false);
            $table->boolean('practice')->default(false);
            $table->boolean('same_day_relearning')->default(false);
            $table->json('interval_cap')->nullable();
            $table->index(['target_id', 'exposed_at'], 'cloze_attempt_target_exposure');
            $table->index(['target_id', 'status', 'reviewed_at'], 'cloze_attempt_target_evidence');
        });
    }

    public function down(): void
    {
        Schema::table('cloze_pilot_attempts', function (Blueprint $table): void {
            $table->dropIndex('cloze_attempt_target_exposure');
            $table->dropIndex('cloze_attempt_target_evidence');
        });
        Schema::table('cloze_pilot_attempts', fn (Blueprint $table) => $table->dropColumn([
            'evidence_version', 'study_day', 'study_time_zone', 'previous_family_exposed_at', 'shown_at', 'separation_until',
            'primed', 'practice', 'same_day_relearning', 'interval_cap',
        ]));
        Schema::table('cloze_pilot_contexts', fn (Blueprint $table) => $table->dropColumn('evidence_version'));
        Schema::table('cloze_pilot_targets', fn (Blueprint $table) => $table->dropColumn([
            'policy_settings', 'policy_state', 'policy_version', 'production_activated_at',
        ]));
    }
};
