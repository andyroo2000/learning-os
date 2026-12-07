<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Reviews\Actions\ReviewCardAction;
use App\Domain\Reviews\Data\ReviewCardData;

final class GradeClozeAttempt
{
    public function __construct(private readonly ReviewCardAction $review, private readonly RefreshClozePolicy $policy) {}

    public function handle(ClozePilotAttempt $attempt, ClozePilotTarget $target, string $grade): void
    {
        if ($attempt->status !== 'revealed' || ! in_array($grade, ['again', 'hard', 'good', 'easy'], true)) {
            throw new ClozePilotConflict('reveal_required', 'Reveal the answer before grading.');
        }
        $attempt->grade = $grade;
        $attempt->reviewed_at = now();
        $attempt->study_day = now()->setTimezone($attempt->study_time_zone ?? $target->time_zone)->toDateString();
        $attempt->primed = $attempt->primed || ClozeExposure::interveningPreview($attempt);
        ClozeExposure::record($attempt, $target, 'grade');
        if ($attempt->primed || $attempt->practice) {
            $attempt->status = 'practice';
            $attempt->practice = true;
            $attempt->saveOrFail();

            return;
        }
        $attempt->status = 'grading';
        $attempt->saveOrFail();
        if ($attempt->card_id === $target->production_card_id) {
            $this->policy->handle($target, $attempt);
            ClozeIntervalCap::prepare($target, $attempt);
        }
        $this->review->handle(ReviewCardData::fromInput(
            cardId: $attempt->card_id, rating: $grade, reviewedAt: $attempt->reviewed_at, id: $attempt->id,
        ));
        $attempt->status = 'graded';
        $attempt->saveOrFail();
        $this->policy->handle($target);
    }
}
