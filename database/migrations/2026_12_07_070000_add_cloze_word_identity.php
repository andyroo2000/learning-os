<?php

use App\Domain\Study\ClozePilot\ClozeWordIdentity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            Schema::table('cloze_pilot_targets', fn (Blueprint $table) => $table->string('word_identity_key', 64)->nullable());
            DB::table('cloze_pilot_targets')->whereNotNull('word_reading')->orderBy('id')->chunkById(200, function ($targets): void {
                foreach ($targets as $target) {
                    DB::table('cloze_pilot_targets')->where('id', $target->id)->update([
                        'word_identity_key' => ClozeWordIdentity::key($target->label, $target->word_reading, $target->sense),
                    ]);
                }
            });
            // Existing collisions fail the migration rather than silently choosing a schedule.
            Schema::table('cloze_pilot_targets', fn (Blueprint $table) => $table->unique(['user_id', 'word_identity_key'], 'cloze_word_identity_unique'));
        });
    }

    public function down(): void
    {
        Schema::table('cloze_pilot_targets', function (Blueprint $table): void {
            $table->dropUnique('cloze_word_identity_unique');
            $table->dropColumn('word_identity_key');
        });
    }
};
