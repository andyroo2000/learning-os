<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Models\Card;

final class ClozeExposure
{
    public static function begin(ClozePilotAttempt $attempt, ClozePilotTarget $target, Card $card, string $kind = 'display'): void
    {
        $attempt->shown_at = now();
        $attempt->study_time_zone = $target->time_zone;
        $attempt->study_day = now()->setTimezone($target->time_zone)->toDateString();
        $attempt->previous_family_exposed_at = ClozePilotAttempt::query()->where('target_id', $target->id)->max('exposed_at');
        $attempt->same_day_relearning = ClozeSameDayRelearning::forCard($card, $attempt->shown_at, $target->time_zone);
        self::record($attempt, $target, $kind);
    }

    public static function record(ClozePilotAttempt $attempt, ClozePilotTarget $target, string $kind = 'display'): void
    {
        $attempt->study_time_zone ??= $target->time_zone;
        $attempt->exposed_at = now();
        $nextDay = $attempt->exposed_at->copy()->setTimezone($attempt->study_time_zone)->addDay()->startOfDay()->utc();
        $elapsed = $attempt->exposed_at->copy()->addHours(ClozePolicySettings::forTarget($target)['separationHours']);
        $attempt->separation_until = $elapsed->max($nextDay);
        ClozeExposureEvent::append($attempt, $kind);
    }

    public static function interveningPreview(ClozePilotAttempt $attempt): bool
    {
        return ClozePilotAttempt::query()->where('target_id', $attempt->target_id)->where('id', '!=', $attempt->id)
            ->where('exposed_at', '>=', $attempt->shown_at ?? $attempt->created_at)
            ->where(function ($query) use ($attempt): void {
                $query->where('card_id', '!=', $attempt->card_id)->orWhere('status', 'preview')->orWhere('practice', true);
            })->exists();
    }
}
