<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\ClozeQueue\ClozeQueueSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeQueueSnapshotTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_selection_uses_one_sibling_and_preserves_original_due_dates(): void
    {
        $this->travelTo(now()->startOfSecond());
        ['user' => $user, 'target' => $target, 'production' => $production, 'recognition' => $recognition] = $this->pilot();
        foreach ([$production, $recognition] as $card) {
            $card->forceFill(['study_status' => CardStudyStatus::Review, 'introduced_at' => now()->subMonth(), 'due_at' => now()->subDay()])->saveOrFail();
        }
        $snapshot = ClozeQueueSnapshot::load($user->id);
        $this->assertSame([$production->id], $snapshot->ready(now())->modelKeys());
        $attempt = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $snapshot = ClozeQueueSnapshot::load($user->id);
        $this->assertContains($recognition->id, $snapshot->delayed(now())->modelKeys());
        $this->assertTrue($recognition->fresh()->due_at->equalTo(now()->subDay()));
        $this->assertTrue($snapshot->availability[$recognition->id]->gte(now()->addHours(24)));
        $this->assertCount(1, $snapshot->ready(now()->addDays(5)));
    }

    public function test_legacy_selection_stays_closed_and_explicit_selection_is_owner_scoped(): void
    {
        ['user' => $user, 'production' => $production] = $this->pilot();
        $this->assertFalse(Card::query()->whereProgressionAvailable()->whereKey($production->id)->exists());
        $ids = ClozeQueueSnapshot::load($user->id)->ready(now())->modelKeys();
        $this->assertTrue(Card::query()->ownedByActiveDeck($user->id)->whereProgressionAvailable($ids)->whereKey($production->id)->exists());
        $this->assertTrue(ClozeQueueSnapshot::load($user->id + 1000)->cards->isEmpty());
        $production->forceFill(['study_status' => CardStudyStatus::Suspended])->saveOrFail();
        $this->assertContains($production->id, ClozeQueueSnapshot::load($user->id)->blocked()->modelKeys());
    }

    public function test_selection_and_counts_reuse_a_constant_number_of_grouped_reads(): void
    {
        ['user' => $user, 'production' => $production, 'target' => $target] = $this->pilot();
        $small = $this->queryCount($user->id);
        for ($index = 0; $index < 20; $index++) {
            Card::factory()->create(['deck_id' => $production->deck_id, 'cloze_pilot_target_id' => $target->id]);
        }
        $this->assertSame($small, $this->queryCount($user->id));
        $this->assertSame(4, $small);
    }

    private function queryCount(int $userId): int
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $snapshot = ClozeQueueSnapshot::load($userId);
        $snapshot->ready(now());
        $snapshot->delayed(now());
        $snapshot->blocked();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
