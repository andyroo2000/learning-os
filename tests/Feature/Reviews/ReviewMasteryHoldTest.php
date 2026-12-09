<?php

namespace Tests\Feature\Reviews;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Flashcards\Support\CardSchedulerState;
use App\Domain\Reviews\Actions\ReviewCardAction;
use App\Domain\Reviews\Actions\UndoCardReviewEventAction;
use App\Domain\Reviews\Data\ReviewCardData;
use App\Domain\Reviews\Support\CardReviewStateSnapshot;
use App\Domain\Study\ClozeOffline\ClozeScheduleTransition;
use App\Domain\Sync\Enums\SyncFeedOperation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AssertsCardSyncFeedEntries;
use Tests\TestCase;

class ReviewMasteryHoldTest extends TestCase
{
    use AssertsCardSyncFeedEntries;
    use RefreshDatabase;

    public function test_replay_and_sync_agree_on_a_hold_and_undo_restores_each_snapshot(): void
    {
        $at = Carbon::parse('2026-12-01T12:00:00Z');
        $status = CardStudyStatus::Review;
        $card = Card::factory()->create([
            'study_status' => $status,
            'scheduler_state' => [...CardSchedulerState::fresh($status, $at, $at),
                'stability' => 6.9, 'difficulty' => 9.317, 'reps' => 12,
                'last_review' => $at->copy()->subDays(10)->toJSON()],
        ]);
        $before = CardReviewStateSnapshot::beforeReview($card);
        $offline = ClozeScheduleTransition::review($before, 'hard', $at, false);
        $review = app(ReviewCardAction::class);
        $hard = $review->handle(ReviewCardData::fromInput($card->id, 'hard', $at))->reviewEvent;
        $card->refresh()->load('deck');
        $held = $card->scheduler_state;
        $this->assertSame('apprentice', $held['mastery_hold']);
        $this->assertEquals($offline['scheduler_state'], $held);
        $entry = $this->assertCardSyncPayloadRecorded($card, SyncFeedOperation::Update);
        $this->assertSame('apprentice', $entry->payload['scheduler_state']['mastery_hold']);
        $override = CardSchedulerState::dueOverride($card, $status, $at->copy()->addWeek(), $at);
        $this->assertSame('apprentice', $override['mastery_hold']);

        $again = $review->handle(ReviewCardData::fromInput($card->id, 'again', $card->due_at))->reviewEvent;
        $this->assertArrayNotHasKey('mastery_hold', $card->refresh()->scheduler_state);
        $this->assertSame(CardStudyStatus::Relearning, $card->study_status);

        $undo = app(UndoCardReviewEventAction::class);
        $this->assertEquals($held, $undo->handle($again)->scheduler_state);
        $this->assertEquals($before['scheduler_state'], $undo->handle($hard)->scheduler_state);
    }
}
