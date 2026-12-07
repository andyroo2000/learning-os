<?php

namespace App\Domain\Study\ClozeQueue;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\Models\StudySettings;
use Illuminate\Support\Carbon;

final class ClozeNewCardEligibility
{
    public static function allows(Card $card, ?StudySettings $settings, Carbon $now): bool
    {
        if ($card->new_queue_position === null) {
            return false;
        }
        $priority = $card->priority_until?->gt($now) ?? false;
        $policy = $priority ? $card->selection_policy?->value : 'standard';
        if ($card->learn_soon || $policy === 'review_soon') {
            return ($settings?->lesson_followup_lane_weight ?? StudySettings::DEFAULT_LESSON_FOLLOWUP_LANE_WEIGHT) > 0;
        }
        if ($policy === 'sprinkled') {
            return ($settings?->wanikani_lane_weight ?? StudySettings::DEFAULT_WANIKANI_LANE_WEIGHT) > 0;
        }

        return ($settings?->standard_lane_weight ?? StudySettings::DEFAULT_STANDARD_LANE_WEIGHT) > 0;
    }
}
