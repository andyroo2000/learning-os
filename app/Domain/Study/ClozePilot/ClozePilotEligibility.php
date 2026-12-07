<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Models\Card;
use Illuminate\Support\Carbon;

final class ClozePilotEligibility
{
    public static function availableAt(Card $card, ClozePilotTarget $target, ?ClozePilotAvailabilitySnapshot $snapshot = null): ?Carbon
    {
        $snapshot ??= ClozePilotAvailabilitySnapshot::load([$target->id]);
        if (ClozePolicyEligibility::reason($card, $target, $snapshot) !== null) {
            return null;
        }

        return self::withoutLearningPolicy($card, $target, $snapshot);
    }

    public static function withoutLearningPolicy(Card $card, ClozePilotTarget $target, ClozePilotAvailabilitySnapshot $snapshot): ?Carbon
    {
        if (! $card->isProgressionAvailable() || in_array($card->study_status, [CardStudyStatus::Suspended, CardStudyStatus::Buried], true)) {
            return null;
        }
        if (! ClozeSourceAvailability::allows($card)) {
            return null;
        }
        if ($card->id === $target->production_card_id && ! $snapshot->hasContext($target->id)) {
            return null;
        }

        return self::delayedDue($card, $target, $snapshot);
    }

    private static function delayedDue(Card $card, ClozePilotTarget $target, ClozePilotAvailabilitySnapshot $snapshot): Carbon
    {
        $due = $card->due_at?->copy() ?? Carbon::createFromTimestampUTC(0);
        if ($card->introduced_at === null && $card->introduction_available_at !== null) {
            $due = $due->max($card->introduction_available_at);
        }
        $burial = $snapshot->burial($target->id, $card->id);
        if ($burial !== null) {
            $due = $due->max(Carbon::parse($burial, 'UTC'));
        }
        $separation = $snapshot->separationUntil($target->id, $card->id);
        if ($separation !== null) {
            $due = $due->max(Carbon::parse($separation, 'UTC'));
        }
        $exposure = $snapshot->siblingExposure($target->id, $card->id);
        if ($exposure === null) {
            return $due;
        }

        $exposedAt = Carbon::parse($exposure, 'UTC');
        $elapsed = $exposedAt->copy()->addHours(ClozePolicySettings::forTarget($target)['separationHours']);
        $nextDay = $exposedAt->copy()->setTimezone($target->time_zone)->addDay()->startOfDay()->utc();

        return $due->max($elapsed)->max($nextDay);
    }
}
