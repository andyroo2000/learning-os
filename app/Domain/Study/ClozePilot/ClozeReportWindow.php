<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Study\ClozeOffline\ClozeOfflineLease;
use Illuminate\Support\Carbon;

final class ClozeReportWindow
{
    public static function validate(ClozePilotAttempt $attempt, array $input): Carbon
    {
        $at = Carbon::parse($input['reportedAt']);
        if (! self::withinShownWindow($attempt->shown_at, $at)) {
            throw new ClozePilotConflict('report_unavailable', 'Report the displayed example after it has been shown.');
        }
        if (! in_array($attempt->status, ['started', 'revealed', 'stale', 'reported'], true)) {
            throw new ClozePilotConflict('closed_attempt', 'This attempt has already been completed.');
        }
        if ($attempt->context_id === null) {
            throw new ClozePilotConflict('no_context', 'This attempt has no cloze context to report.');
        }
        self::requireLeaseWindow($attempt, $at);

        return $at;
    }

    private static function requireLeaseWindow(ClozePilotAttempt $attempt, Carbon $at): void
    {
        if ($attempt->offline_input === null) {
            return;
        }
        $lease = ClozeOfflineLease::query()->find($attempt->offline_lease_id);
        if (! self::withinLease($lease, $at)) {
            throw new ClozePilotConflict('report_expired', 'This report occurred outside the prepared review window.');
        }
    }

    private static function withinShownWindow(?Carbon $shown, Carbon $at): bool
    {
        return $shown !== null && $at->betweenIncluded($shown, now()->addSeconds(30));
    }

    private static function withinLease(?ClozeOfflineLease $lease, Carbon $at): bool
    {
        return $lease !== null && $at->betweenIncluded($lease->issued_at, $lease->expires_at);
    }
}
