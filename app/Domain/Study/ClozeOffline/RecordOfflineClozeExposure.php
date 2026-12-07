<?php

namespace App\Domain\Study\ClozeOffline;

use App\Domain\Study\ClozePilot\ClozeExposureEvent;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozePilot\ClozePolicySettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class RecordOfflineClozeExposure
{
    public static function handle(ClozePilotAttempt $attempt, ClozePilotTarget $target, array $input): void
    {
        $kind = in_array($input['kind'], ['preview', 'audio'], true) ? $input['kind'] : 'display';
        foreach (['shownAt' => $kind, 'revealedAt' => 'reveal', 'reviewedAt' => 'grade'] as $field => $phase) {
            if ($input[$field] !== null) {
                self::phase($attempt, $target, Carbon::parse($input[$field]), $phase);
            }
        }
    }

    private static function phase(ClozePilotAttempt $attempt, ClozePilotTarget $target, Carbon $at, string $kind): void
    {
        $existing = DB::table('cloze_exposure_events')->where('attempt_id', $attempt->id)
            ->where('kind', $kind)->where('occurred_at', $at->format('Y-m-d H:i:s.v'))->exists();
        if ($existing) {
            return;
        }
        $projection = clone $attempt;
        $projection->exposed_at = $at;
        $deadline = $at->copy()->addHours(ClozePolicySettings::forTarget($target)['separationHours']);
        $projection->separation_until = $deadline->max($at->copy()->setTimezone($attempt->study_time_zone)->addDay()->startOfDay()->utc());
        ClozeExposureEvent::append($projection, $kind);
        $attempt->exposed_at = $attempt->exposed_at === null ? $at : $attempt->exposed_at->max($at);
        $attempt->separation_until = $attempt->separation_until === null
            ? $projection->separation_until : $attempt->separation_until->max($projection->separation_until);
    }
}
