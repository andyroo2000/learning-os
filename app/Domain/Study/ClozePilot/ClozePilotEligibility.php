<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Models\Card;
use Illuminate\Support\Carbon;

final class ClozePilotEligibility
{
    public static function availableAt(Card $card, ClozePilotTarget $target): ?Carbon
    {
        if (! $card->isProgressionAvailable() || in_array($card->study_status, [CardStudyStatus::Suspended, CardStudyStatus::Buried], true)) {
            return null;
        }
        if ($card->id === $target->production_card_id && ! ClozePilotContext::query()->where('target_id', $target->id)->whereNull('disabled_at')->exists()) {
            return null;
        }

        $due = $card->due_at?->copy() ?? Carbon::createFromTimestampUTC(0);
        $burial = ClozePilotAttempt::query()->where('target_id', $target->id)
            ->where('card_id', $card->id)->max('buried_until');
        if ($burial !== null) {
            $due = $due->max(Carbon::parse($burial, 'UTC'));
        }
        $exposure = ClozePilotAttempt::query()->where('target_id', $target->id)
            ->where('card_id', '!=', $card->id)->max('exposed_at');
        if ($exposure === null) {
            return $due;
        }

        $exposedAt = Carbon::parse($exposure, 'UTC');
        $elapsed = $exposedAt->copy()->addHours(24);
        $nextDay = $exposedAt->copy()->setTimezone($target->time_zone)->addDay()->startOfDay()->utc();

        return $due->max($elapsed)->max($nextDay);
    }
}
