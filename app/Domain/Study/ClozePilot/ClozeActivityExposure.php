<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\ClozeOffline\ClozeReconciliationHistory;
use App\Domain\Study\ClozeOffline\ReconcileClozeExposures;
use Illuminate\Support\Carbon;

final class ClozeActivityExposure
{
    public static function record(ClozePilotAttempt $attempt, ClozePilotTarget $target, Card $card, array $input): void
    {
        if (! isset($input['occurredAt'])) {
            ClozeExposure::begin($attempt, $target, $card, $input['kind']);
            $attempt->saveOrFail();

            return;
        }
        $at = Carbon::parse($input['occurredAt']);
        $attempt->shown_at = $at;
        $attempt->study_time_zone = $target->time_zone;
        $attempt->study_day = $at->copy()->setTimezone($target->time_zone)->toDateString();
        ClozeTimedExposure::append($attempt, $target, $at, $input['kind']);
        // Late audio/preview receipts can invalidate a review already accepted on
        // another device. Reuse canonical demotion and scheduler replay.
        app(ReconcileClozeExposures::class)->handle($target, ClozeReconciliationHistory::since($target, $at));
    }
}
