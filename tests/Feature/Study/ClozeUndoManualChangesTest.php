<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Actions\PerformCardStudyAction;
use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Support\CardSchedulerState;
use App\Domain\Reviews\Support\CardReviewStateSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeUndoManualChangesTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_undo_keeps_later_manual_suspension_and_exposure_but_removes_grade_evidence(): void
    {
        [$target, $card, $attempt, $before] = $this->graded();
        app(PerformCardStudyAction::class)->handle($card->fresh(), 'suspend');
        $exposures = $this->countExposures();
        $this->deleteJson('/api/card-review-events/'.$attempt['id'])->assertOk();
        $restored = $card->fresh();
        $this->assertSame(CardStudyStatus::Suspended, $restored->study_status);
        $this->assertSame($before['scheduler_state'], $restored->scheduler_state);
        $this->assertFalse($target->fresh()->policy_state['productionSuccess']);
        $this->assertSame($exposures, $this->countExposures());
        $this->assertDatabaseMissing('card_review_events', ['id' => $attempt['id']]);
        $this->assertDatabaseHas('cloze_pilot_attempts', ['id' => $attempt['id'], 'status' => 'graded']);
    }

    public function test_undo_preserves_manual_due_without_preserving_the_removed_grades_memory(): void
    {
        [, $card, $attempt, $before] = $this->graded();
        $due = now()->addDays(20)->startOfSecond();
        app(PerformCardStudyAction::class)->handle($card->fresh(), 'set_due', 'custom_date', $due->toJSON());
        $this->deleteJson('/api/card-review-events/'.$attempt['id'])->assertOk();
        $restored = $card->fresh();
        $this->assertTrue($restored->due_at->equalTo($due));
        $this->assertSame($due->toJSON(), $restored->scheduler_state['due']);
        $this->assertSame($before['scheduler_state']['stability'], $restored->scheduler_state['stability']);
        $this->assertSame($before['scheduler_state']['reps'], $restored->scheduler_state['reps']);
        $this->assertSame($before['last_reviewed_at'], $restored->last_reviewed_at?->toJSON());
    }

    public function test_undo_keeps_a_later_forget_reset(): void
    {
        [, $card, $attempt] = $this->graded();
        app(PerformCardStudyAction::class)->handle($card->fresh(), 'forget');
        $forgotten = CardReviewStateSnapshot::beforeReview($card->fresh());
        $this->deleteJson('/api/card-review-events/'.$attempt['id'])->assertOk();
        $this->assertSame($forgotten, CardReviewStateSnapshot::beforeReview($card->fresh()));
    }

    public function test_undo_of_first_lesson_does_not_requeue_a_manually_suspended_card(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $card->forceFill(['study_status' => CardStudyStatus::New, 'scheduler_state' => null,
            'introduced_at' => null, 'due_at' => null, 'new_queue_position' => 20])->saveOrFail();
        $attempt = $this->postJson('/api/study/cloze-pilot/'.$target->id.'/begin',
            ['cardId' => $card->id, 'lesson' => true])->assertOk()->json('attempt');
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'good')->assertOk();
        app(PerformCardStudyAction::class)->handle($card->fresh(), 'suspend');
        $this->deleteJson('/api/card-review-events/'.$attempt['id'])->assertOk();
        $this->assertSame(CardStudyStatus::Suspended, $card->fresh()->study_status);
        $this->assertNull($card->fresh()->new_queue_position);
    }

    public function test_first_lesson_manual_due_survives_with_fresh_memory_state(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $card->forceFill(['study_status' => CardStudyStatus::New, 'scheduler_state' => null,
            'introduced_at' => null, 'due_at' => null, 'new_queue_position' => 20])->saveOrFail();
        $attempt = $this->postJson('/api/study/cloze-pilot/'.$target->id.'/begin',
            ['cardId' => $card->id, 'lesson' => true])->assertOk()->json('attempt');
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'good')->assertOk();
        $due = now()->addDays(20)->startOfSecond();
        app(PerformCardStudyAction::class)->handle($card->fresh(), 'set_due', 'custom_date', $due->toJSON());
        $this->deleteJson('/api/card-review-events/'.$attempt['id'])->assertOk();
        $state = $card->fresh()->scheduler_state;
        $this->assertTrue($card->fresh()->due_at->equalTo($due));
        $this->assertSame($due->toJSON(), $state['due']);
        $this->assertSame(0, $state['reps']);
        $this->assertSame(0.1, $state['stability']);
        $this->assertNull($state['last_review']);
    }

    private function graded(): array
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $state = [...CardSchedulerState::fresh(CardStudyStatus::Review, now()->subDay()), 'stability' => 14, 'reps' => 4];
        $card->forceFill(['study_status' => CardStudyStatus::Review, 'scheduler_state' => $state,
            'introduced_at' => now()->subDays(10), 'due_at' => now()->subDay(), 'new_queue_position' => null])->saveOrFail();
        $before = CardReviewStateSnapshot::beforeReview($card);
        $attempt = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'good')->assertOk();

        return [$target, $card, $attempt, $before];
    }

    private function countExposures(): int
    {
        return DB::table('cloze_exposure_events')->count();
    }
}
