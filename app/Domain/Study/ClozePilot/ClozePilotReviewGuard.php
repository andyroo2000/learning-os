<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Reviews\Data\ReviewCardData;

final class ClozePilotReviewGuard
{
    public static function check(Card $card, ?ReviewCardData $data = null): void
    {
        if ($card->cloze_pilot_target_id === null) {
            return;
        }

        // Only CompleteClozePilotAttempt can create a grading permit. It does so
        // under the owner/card locks, in the same transaction as the canonical review.
        $permit = $data === null ? null : ClozePilotAttempt::query()
            ->whereKey($data->id)->where('card_id', $card->id)
            ->where('target_id', $card->cloze_pilot_target_id)
            ->where('status', 'grading')->where('grade', $data->rating)->first();

        if ($permit === null || ! $permit->reviewed_at->equalTo($data->reviewedAt)) {
            throw new ClozePilotConflict('upgrade_required', 'This card requires the online rotating cloze pilot.');
        }
    }
}
