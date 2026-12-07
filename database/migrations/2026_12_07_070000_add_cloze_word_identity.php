<?php

use App\Domain\Study\ClozePilot\ClozeWordIdentityV1;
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
                        'word_identity_key' => ClozeWordIdentityV1::key($target->label, $target->word_reading, $target->sense),
                    ]);
                }
            });
            $this->assertNoCollisions();
            // Existing collisions fail the migration rather than silently choosing a schedule.
            Schema::table('cloze_pilot_targets', fn (Blueprint $table) => $table->unique(['user_id', 'word_identity_key'], 'cloze_word_identity_unique'));
        });
    }

    private function assertNoCollisions(): void
    {
        $duplicate = DB::table('cloze_pilot_targets')->whereNotNull('word_identity_key')
            ->select('user_id', 'word_identity_key')->groupBy('user_id', 'word_identity_key')->havingRaw('COUNT(*) > 1')->first();
        if ($duplicate === null) {
            return;
        }
        $ids = DB::table('cloze_pilot_targets')->where('user_id', $duplicate->user_id)
            ->where('word_identity_key', $duplicate->word_identity_key)->orderBy('id')->pluck('id')->implode(', ');
        throw new RuntimeException('Resolve duplicate cloze word targets before migrating: '.$ids);
    }

    public function down(): void
    {
        Schema::table('cloze_pilot_targets', function (Blueprint $table): void {
            $table->dropUnique('cloze_word_identity_unique');
            $table->dropColumn('word_identity_key');
        });
    }
};
