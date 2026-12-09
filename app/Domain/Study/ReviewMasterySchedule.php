<?php

namespace App\Domain\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Support\FsrsReviewScheduler;
use App\Domain\Reviews\Enums\CardReviewRating;
use App\Domain\Study\Enums\StudyMasteryLevel;
use Illuminate\Support\Carbon;

final class ReviewMasterySchedule
{
    public static function review(?array $schedulerState, CardStudyStatus $studyStatus, CardReviewRating $rating, Carbon $reviewedAt): array
    {
        $next = FsrsReviewScheduler::review($schedulerState, $studyStatus, $rating, $reviewedAt);
        if ($rating !== CardReviewRating::Hard) {
            return $next;
        }

        $beforeLevel = StudyMasteryLevel::fromFsrs($studyStatus, $schedulerState);
        $nextLevel = StudyMasteryLevel::fromFsrs($next['studyStatus'], $next['schedulerState']);
        if ($beforeLevel === StudyMasteryLevel::Apprentice && $nextLevel !== $beforeLevel) {
            $next['schedulerState']['mastery_hold'] = StudyMasteryLevel::Apprentice->value;
        }

        return $next;
    }
}
