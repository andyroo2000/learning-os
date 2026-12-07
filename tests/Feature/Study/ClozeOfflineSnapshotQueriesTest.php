<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\ClozeOffline\CreateClozeOfflineLease;
use App\Domain\Study\ClozePilot\ClozePilotAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeOfflineSnapshotQueriesTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_export_query_count_is_constant_as_family_cards_grow(): void
    {
        ['target' => $target, 'user' => $user, 'recognition' => $card] = $this->pilot();
        $prepare = fn () => app(ClozePilotAccess::class)->locked($user->id, $target->id,
            fn ($locked) => app(CreateClozeOfflineLease::class)->handle($locked, (string) Str::ulid()));
        $initialEvidence = $target->policy_state;
        $small = $this->queries($prepare);
        Card::factory()->count(8)->create(['deck_id' => $card->deck_id, 'cloze_pilot_target_id' => $target->id]);
        // Compare equal starting evidence: both exports perform the same refresh write.
        $target->refresh()->forceFill(['policy_state' => $initialEvidence])->saveOrFail();
        $large = $this->queries($prepare);
        $this->assertGreaterThan(0, $small);
        $this->assertSame($small, $large);
    }

    private function queries(callable $operation): int
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $operation();

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
