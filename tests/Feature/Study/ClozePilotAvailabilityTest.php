<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotCards;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozePilot\ClozePilotView;
use App\Domain\Study\Models\StudyPile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozePilotAvailabilityTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_availability_queries_are_constant_as_cards_and_targets_grow(): void
    {
        ['target' => $target, 'user' => $user, 'recognition' => $sibling] = $this->pilot();
        $attempt = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $attempt['id'], 'bury')->assertOk();
        $targets = ClozePilotTarget::query()->where('user_id', $user->id)->get();
        $small = $this->queryCount(fn () => ClozePilotView::targets($targets, $user->id));
        for ($index = 0; $index < 4; $index++) {
            Card::factory()->create(['deck_id' => $sibling->deck_id, 'cloze_pilot_target_id' => $target->id]);
        }
        $other = $target->replicate();
        $other->production_card_id = Card::factory()->create(['deck_id' => $sibling->deck_id])->id;
        $other->saveOrFail();
        $pile = new StudyPile;
        $pile->forceFill(['user_id' => $user->id, 'title' => 'Quartet', 'is_active' => true])->saveOrFail();
        Card::query()->where('cloze_pilot_target_id', $target->id)->update(['book_pile_id' => $pile->id]);
        $targets = ClozePilotTarget::query()->where('user_id', $user->id)->get();
        $large = $this->queryCount(fn () => ClozePilotView::targets($targets, $user->id));
        $this->assertSame(3, $small);
        $this->assertSame($small, $large);
        $cards = ClozePilotCards::forTarget($target);
        $this->assertSame(2, $this->queryCount(fn () => ClozePilotCards::due($target, $cards)));
        $view = ClozePilotView::target($target);
        $this->assertCount(6, $view['cards']);
        $this->assertNotNull(collect($view['cards'])->firstWhere('id', $sibling->id)['availableAt']);
    }

    public function test_retrying_reveal_does_not_extend_sibling_separation(): void
    {
        ['target' => $target] = $this->pilot();
        $attempt = $this->beginPilot($target->id);
        $first = $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk()->json('target');
        $exposed = ClozePilotAttempt::findOrFail($attempt['id'])->exposed_at->toJSON();
        $this->travel(5)->minutes();
        $retry = $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk()->json('target');
        $this->assertSame($first, $retry);
        $this->assertSame($exposed, ClozePilotAttempt::findOrFail($attempt['id'])->exposed_at->toJSON());
    }

    private function queryCount(callable $operation): int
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
