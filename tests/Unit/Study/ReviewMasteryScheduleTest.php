<?php

namespace Tests\Unit\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Support\CardSchedulerState;
use App\Domain\Flashcards\Support\FsrsReviewScheduler;
use App\Domain\Reviews\Enums\CardReviewRating;
use App\Domain\Study\Enums\StudyMasteryLevel;
use App\Domain\Study\ReviewMasterySchedule;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class ReviewMasteryScheduleTest extends TestCase
{
    public function test_hard_holds_an_apprentice_until_a_qualifying_review(): void
    {
        $status = CardStudyStatus::Review;
        $at = Carbon::parse('2026-02-22T13:01:42Z');
        $before = [...CardSchedulerState::fresh($status, $at, $at),
            'stability' => 6.9, 'difficulty' => 9.317, 'reps' => 12,
            'last_review' => $at->copy()->subDays(10)->toJSON()];
        $fsrs = FsrsReviewScheduler::review($before, $status, CardReviewRating::Hard, $at);
        $held = ReviewMasterySchedule::review($before, $status, CardReviewRating::Hard, $at);
        $this->assertGreaterThanOrEqual(7, $held['schedulerState']['stability']);
        $this->assertEquals($fsrs['dueAt'], $held['dueAt']);
        $this->assertSame([...$fsrs['schedulerState'], 'mastery_hold' => 'apprentice'], $held['schedulerState']);
        $this->assertSame(StudyMasteryLevel::Apprentice, StudyMasteryLevel::fromFsrs($status, $held['schedulerState']));

        foreach ([CardReviewRating::Hard, CardReviewRating::Good, CardReviewRating::Easy] as $rating) {
            $next = ReviewMasterySchedule::review($held['schedulerState'], $status, $rating, $held['dueAt']);
            $level = StudyMasteryLevel::fromFsrs($status, $next['schedulerState']);
            $this->assertSame($rating === CardReviewRating::Hard, $level === StudyMasteryLevel::Apprentice);
        }
    }
}
