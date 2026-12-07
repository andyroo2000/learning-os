<?php

namespace App\Domain\Study\ClozeOffline;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Reviews\Actions\ReviewCardAction;
use App\Domain\Reviews\Data\ReviewCardData;
use App\Domain\Study\ClozePilot\ClozeIntervalCap;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozePilot\ClozeSameDayRelearning;
use App\Domain\Study\ClozePilot\RefreshClozePolicy;

final class GradeOfflineClozeAttempt
{
    public function __construct(private readonly ReviewCardAction $review, private readonly RefreshClozePolicy $policy) {}

    public function handle(ClozeOfflineLease $lease, ClozePilotTarget $target, Card $card, ClozePilotAttempt $attempt): ?string
    {
        $reason = $attempt->primed ? 'primed' : ClozeOfflineReviewEligibility::reason($lease, $target, $card, $attempt);
        if (! $attempt->practice && $reason === null) {
            $reason = ClozeOfflineRotation::accept($target, $card, $attempt);
        }
        if ($attempt->practice || $reason !== null) {
            $attempt->practice = true;
            $attempt->status = 'practice';
            $attempt->saveOrFail();

            return $reason ?? 'voluntary_practice';
        }
        $attempt->status = 'grading';
        $attempt->same_day_relearning = ClozeSameDayRelearning::forCard($card, $attempt->shown_at, $attempt->study_time_zone);
        $attempt->saveOrFail();
        if ($attempt->card_id === $target->production_card_id) {
            $target->production_activated_at ??= $attempt->shown_at;
            $this->policy->handle($target, $attempt);
            ClozeIntervalCap::prepare($target, $attempt);
        }
        $this->review->handle(ReviewCardData::fromInput(cardId: $card->id, rating: $attempt->grade,
            reviewedAt: $attempt->reviewed_at, id: $attempt->id));
        $attempt->status = 'graded';
        $attempt->saveOrFail();
        $this->policy->handle($target);

        return null;
    }
}
