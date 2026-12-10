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
        if ($start === null || ! self::hasMedia($attempt->card_snapshot, $answer)) {
            throw new ClozePilotConflict('playback_outside_review', 'Audio was unavailable on this review surface.');
        }
        // Online playback uses the browser clock, while the reveal uses the server clock.
        $earliest = $attempt->offline_lease_id === null ? $start->copy()->subSecond() : $start;
        if ($at->lt($earliest)) {
            throw new ClozePilotConflict('playback_outside_review', 'Audio was played before this review surface was available.');
        }
        if ($at->gt(now()->addSeconds(30))) {
            throw new ClozePilotConflict('playback_unavailable', 'The playback timestamp is ahead of the server clock.');
        }
        self::requireLeaseWindow($attempt, $at);

        return $at->max($start);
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
