<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Reviews\Models\CardReviewEvent;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozePilotAttemptTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_refresh_freezes_context_and_grading_uses_one_canonical_schedule(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $attempt = $this->beginPilot(strtoupper($target->id));
        $this->assertSame($attempt['id'], $this->beginPilot($target->id)['id']);
        $this->assertSame($card->id, $attempt['card']['syncId']);
        $this->assertStringNotContainsString('延期', $attempt['card']['presentation']['front']['text']);
        $this->assertStringNotContainsString('えんき', $attempt['card']['presentation']['front']['ruby'] ?? '');
        $this->assertNull($attempt['card']['presentation']['front']['media']['audio']);
        $this->assertNotNull($attempt['card']['presentation']['answer']['audio']['url']);
        $this->actOnPilot($target->id, $attempt['id'], 'good')->assertConflict()->assertJsonPath('reason', 'reveal_required');
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'good')->assertOk();
        $state = $card->fresh()->scheduler_state;
        $this->actOnPilot($target->id, $attempt['id'], 'good')->assertOk();
        $this->assertSame($state, $card->fresh()->scheduler_state);
        $this->assertSame(1, CardReviewEvent::query()->count());
        $this->assertSame(2, Card::query()->count());
        $this->assertNotNull($card->fresh()->introduced_at);
        $this->actOnPilot($target->id, $attempt['id'], 'again')->assertConflict();
    }

    public function test_reporting_before_reveal_suppresses_only_selected_context_without_a_grade(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $attempt = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $attempt['id'], 'report')->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'report')->assertOk();
        $this->assertSame(0, CardReviewEvent::query()->count());
        $this->assertNull($card->fresh()->introduced_at);
        $this->assertNotNull(ClozePilotContext::findOrFail($attempt['contextId'])->disabled_at);
        $next = $this->beginPilot($target->id);
        $this->assertNotSame($attempt['contextId'], $next['contextId']);
        $this->assertSame($card->id, $next['card']['syncId']);
        $this->assertSame($attempt['card'], ClozePilotAttempt::findOrFail($attempt['id'])->card_snapshot);
    }

    public function test_reporting_after_reveal_and_exhausting_contexts_keeps_recognition_delayed(): void
    {
        ['target' => $target] = $this->pilot();
        for ($i = 0; $i < 3; $i++) {
            $attempt = $this->beginPilot($target->id);
            $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
            $this->actOnPilot($target->id, $attempt['id'], 'report')->assertOk();
        }
        $this->postJson('/api/study/cloze-pilot/'.$target->id.'/begin')->assertOk()->assertJsonPath('attempt', null);
        $this->travel(25)->hours();
        $this->assertNull($this->beginPilot($target->id)['contextId']);
        $this->travelBack();
    }

    public function test_lapse_reuses_same_context_at_the_scheduled_learning_step(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $first = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $first['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $first['id'], 'again')->assertOk();
        $this->travelTo($card->fresh()->due_at->addSecond());
        $next = $this->beginPilot($target->id);
        $this->assertSame($first['contextId'], $next['contextId']);
        $this->assertNotSame($first['id'], $next['id']);
        $this->travelBack();
    }

    public function test_manual_card_change_invalidates_an_open_attempt(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $first = $this->beginPilot($target->id);
        $card->front_text = 'edited';
        $card->saveOrFail();
        $this->actOnPilot($target->id, $first['id'], 'reveal')->assertConflict()->assertJsonPath('reason', 'stale_attempt');
        $this->assertNotSame($first['id'], $this->beginPilot($target->id)['id']);
    }
}
