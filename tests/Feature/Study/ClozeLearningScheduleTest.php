<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Support\FsrsReviewScheduler;
use App\Domain\Reviews\Enums\CardReviewRating;
use App\Domain\Reviews\Models\CardReviewEvent;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Sync\Enums\SyncFeedOperation;
use App\Domain\Sync\Models\SyncFeedEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AssertsCardSyncFeedEntries;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeLearningScheduleTest extends TestCase
{
    use AssertsCardSyncFeedEntries, ClozePilotFixture, RefreshDatabase;

    public function test_diversity_cap_changes_due_and_scheduled_days_without_changing_fsrs_memory(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $checkpoint = SyncFeedEntry::query()->max('checkpoint');
        $this->freezeSecond();
        $normal = FsrsReviewScheduler::review(null, CardStudyStatus::New, CardReviewRating::Easy, now());
        $this->assertGreaterThan(7, $normal['schedulerState']['scheduled_days']);
        $attempt = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'easy')->assertOk();
        $card->refresh();
        $this->assertSame(now()->addDays(7)->toJSON(), $card->due_at->toJSON());
        $this->assertSame(7, $card->scheduler_state['scheduled_days']);
        $this->assertEquals($normal['schedulerState']['stability'], $card->scheduler_state['stability']);
        $this->assertEquals($normal['schedulerState']['difficulty'], $card->scheduler_state['difficulty']);
        $this->assertSame($card->scheduler_state, CardReviewEvent::findOrFail($attempt['id'])->scheduler_state_after);
        $this->assertSame(7, ClozePilotAttempt::findOrFail($attempt['id'])->interval_cap['days']);
        $this->assertCardSyncPayloadRecorded($card->load('deck'), SyncFeedOperation::Update, $checkpoint);
    }

    public function test_retried_grade_preserves_original_cap_after_readiness_changes(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $attempt = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'easy')->assertOk();
        $schedule = $card->fresh()->scheduler_state;
        $target->policy_state = ['usableContexts' => 3, 'diverse' => true];
        $target->saveOrFail();
        $this->actOnPilot($target->id, $attempt['id'], 'easy')->assertOk();
        $this->assertSame($schedule, $card->fresh()->scheduler_state);
        $this->assertSame($schedule, CardReviewEvent::findOrFail($attempt['id'])->scheduler_state_after);
        $this->assertDatabaseCount('card_review_events', 1);
    }

    public function test_second_context_on_a_later_day_lifts_cap_and_undo_removes_that_evidence(): void
    {
        ['target' => $target, 'production' => $card, 'recognition' => $sibling] = $this->pilot();
        $sibling->study_status = CardStudyStatus::Suspended;
        $sibling->saveOrFail();
        $first = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $first['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $first['id'], 'easy')->assertOk();
        $this->travelTo($card->fresh()->due_at->addSecond());
        $second = $this->beginPilot($target->id);
        $this->assertNotSame($first['contextId'], $second['contextId']);
        $this->actOnPilot($target->id, $second['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $second['id'], 'easy')->assertOk();
        $this->assertTrue($target->fresh()->policy_state['diverse']);
        $this->assertGreaterThan(7, $card->fresh()->scheduler_state['scheduled_days']);
        $this->deleteJson('/api/card-review-events/'.$second['id'])->assertOk();
        $this->assertFalse($target->fresh()->policy_state['diverse']);
        $this->assertNotNull(ClozePilotAttempt::findOrFail($second['id'])->exposed_at);
    }

    public function test_one_context_fallback_uses_normal_fsrs_and_cannot_earn_retirement(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $contexts = ClozePilotContext::query()->where('target_id', $target->id)->get();
        foreach ($contexts->skip(1) as $context) {
            $context->disabled_at = now();
            $context->saveOrFail();
        }
        $attempt = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'easy')->assertOk();
        $this->assertGreaterThan(7, $card->fresh()->scheduler_state['scheduled_days']);
        $this->assertFalse($target->fresh()->policy_state['meaningRetirementEarned']);
    }
}
