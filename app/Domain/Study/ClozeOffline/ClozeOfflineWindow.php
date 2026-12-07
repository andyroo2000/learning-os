<?php

namespace App\Domain\Study\ClozeOffline;

use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

final class ClozeOfflineWindow
{
    public static function validate(ClozeOfflineLease $lease, array $input): void
    {
        if ($input['timeZone'] !== ($lease->snapshot['target']['timeZone'] ?? null)) {
            throw ValidationException::withMessages(['timeZone' => 'Use the study timezone frozen in this prepared bundle.']);
        }
        $previous = $lease->issued_at;
        $latest = $lease->expires_at->copy()->min(now()->addSeconds(30));
        foreach (['shownAt', 'revealedAt', 'reviewedAt'] as $key) {
            if ($input[$key] === null) {
                continue;
            }
            $at = Carbon::parse($input[$key]);
            if ($at->lt($previous) || $at->gt($latest)) {
                throw ValidationException::withMessages([$key => 'Offline times must be ordered within the prepared bundle window and cannot be in the future.']);
            }
            $previous = $at;
        }
    }
}
