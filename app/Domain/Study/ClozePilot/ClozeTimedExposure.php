<?php

namespace App\Domain\Study\ClozePilot;

use Illuminate\Support\Carbon;

final class ClozeTimedExposure
{
    public static function append(ClozePilotAttempt $attempt, ClozePilotTarget $target, Carbon $at, string $kind): void
    {
        $projection = clone $attempt;
        $projection->exposed_at = $at;
        $nextDay = $at->copy()->setTimezone($attempt->study_time_zone)->addDay()->startOfDay()->utc();
        $projection->separation_until = $at->copy()->addHours(ClozePolicySettings::forTarget($target)['separationHours'])->max($nextDay);
        ClozeExposureEvent::append($projection, $kind);
        $attempt->exposed_at = $attempt->exposed_at === null ? $at : $attempt->exposed_at->max($at);
        $attempt->separation_until = $attempt->separation_until === null
            ? $projection->separation_until : $attempt->separation_until->max($projection->separation_until);
        $attempt->saveOrFail();
    }
}
