<?php

namespace App\Domain\Study\ClozeQueue;

use App\Domain\Flashcards\Enums\CardSelectionPolicy;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\Models\StudySettings;
use App\Domain\Study\Support\StudyPileAccess;
use App\Domain\Study\Support\StudyPileQueue;
use Illuminate\Support\Carbon;

final class ClozeLessonScope
{
    public static function allows(Card $card, array $scope, ?StudySettings $settings, Carbon $now): bool
    {
        if ($card->new_queue_position === null) {
            return false;
        }
        if (isset($scope['cohortId'])) {
            return $card->introduction_cohort_id === $scope['cohortId'];
        }
        if (isset($scope['pileId'])) {
            return self::inPile($card, $scope['pileId'], $now);
        }

        return ClozeNewCardEligibility::allows($card, $settings, $now);
    }

    public static function inPile(Card $card, string $pileId, Carbon $now): bool
    {
        return match ($pileId) {
            StudyPileQueue::UNCATEGORIZED => $card->book_pile_id === null,
            StudyPileQueue::LEARN_SOON => self::learnSoon($card, $now),
            default => $card->book_pile_id === StudyPileAccess::id($pileId),
        };
    }

    public static function learnSoon(Card $card, Carbon $now): bool
    {
        return $card->learn_soon || ($card->selection_policy === CardSelectionPolicy::ReviewSoon && $card->priority_until?->gt($now));
    }
}
