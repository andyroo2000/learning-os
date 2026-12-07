<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Study\ClozeOffline\ClozeOfflineLease;
use Illuminate\Support\Carbon;

final class ClozePlaybackWindow
{
    public static function validate(ClozePilotAttempt $attempt, array $input): Carbon
    {
        $at = Carbon::parse($input['playedAt']);
        $answer = $input['surface'] === 'answer';
        $start = $answer ? $attempt->revealed_at : $attempt->shown_at;
        if (! self::withinWindow($start, $at)
            || ! self::hasMedia($attempt->card_snapshot, $answer)) {
            throw new ClozePilotConflict('playback_unavailable', 'Play audio from the displayed review after its required reveal.');
        }
        self::requireLeaseWindow($attempt, $at);

        return $at;
    }

    private static function withinWindow(?Carbon $start, Carbon $at): bool
    {
        return $start !== null && $at->gte($start) && $at->lte(now()->addSeconds(30));
    }

    private static function requireLeaseWindow(ClozePilotAttempt $attempt, Carbon $at): void
    {
        if ($attempt->offline_lease_id === null) {
            if ($attempt->offline_input !== null) {
                throw new ClozePilotConflict('playback_expired', 'The prepared review window is no longer available.');
            }

            return;
        }
        $lease = ClozeOfflineLease::query()->findOrFail($attempt->offline_lease_id);
        if ($at->lt($lease->issued_at) || $at->gt($lease->expires_at)) {
            throw new ClozePilotConflict('playback_expired', 'This playback occurred outside the prepared review window.');
        }
    }

    private static function hasMedia(array $snapshot, bool $answer): bool
    {
        if (isset($snapshot['presentation'])) {
            $reference = data_get($snapshot, $answer ? 'presentation.answer.audio' : 'presentation.front.media.audio');
        } elseif ($answer) {
            // Rotated offline contexts intentionally omit the anchor presentation.
            $reference = data_get($snapshot, 'answer.answerAudio') ?? data_get($snapshot, 'prompt.cueAudio');
        } else {
            $reference = ($snapshot['cardType'] ?? null) === 'cloze' ? null : data_get($snapshot, 'prompt.cueAudio');
        }

        return is_array($reference) && $reference !== [];
    }
}
