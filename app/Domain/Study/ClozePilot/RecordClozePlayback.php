<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Study\ClozeOffline\ClozeReconciliationHistory;
use App\Domain\Study\ClozeOffline\ReconcileClozeExposures;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

final class RecordClozePlayback
{
    public function __construct(private readonly ClozePilotAccess $access, private readonly ReconcileClozeExposures $reconcile) {}

    public function handle(int $userId, string $targetId, string $attemptId, array $input): array
    {
        abort_unless(Str::isUlid(trim($attemptId)), 404);
        $attemptId = strtolower(trim($attemptId));
        $input = ClozePlaybackInput::validate($input);
        $activityId = $input['id'];
        unset($input['id']);

        return $this->access->locked($userId, $targetId, function (ClozePilotTarget $target) use ($attemptId, $activityId, $input): array {
            $receipt = ClozePlaybackReceipt::query()->find($activityId);
            if ($receipt !== null) {
                return $this->retry($receipt, $target, $attemptId, $input);
            }
            $attempt = ClozePilotAttempt::query()->where('target_id', $target->id)->whereKey($attemptId)->firstOrFail();
            abort_unless(ClozePilotCards::forTarget($target, true)->contains('id', $attempt->card_id), 404);
            $at = ClozePlaybackWindow::validate($attempt, $input);
            $this->append($attempt, $target, $at, $input['surface']);
            $invalidated = $this->reconcile->handle($target, ClozeReconciliationHistory::since($target, $at));
            $outcome = ['activityId' => $activityId, 'attemptId' => $attemptId, 'status' => 'recorded', 'invalidatedReviewIds' => $invalidated];
            $receipt = new ClozePlaybackReceipt;
            $receipt->forceFill(['id' => $activityId, 'target_id' => $target->id, 'attempt_id' => $attemptId,
                'input' => $input, 'outcome' => $outcome, 'created_at' => now()])->saveOrFail();

            return $outcome;
        });
    }

    private function retry(ClozePlaybackReceipt $receipt, ClozePilotTarget $target, string $attemptId, array $input): array
    {
        abort_unless($receipt->target_id === $target->id, 404);
        $stored = $receipt->input;
        ksort($stored);
        ksort($input);
        if ($receipt->attempt_id !== $attemptId || $stored !== $input) {
            throw new ClozePilotConflict('playback_changed', 'Use a new identity for each audio playback.');
        }

        return $receipt->outcome;
    }

    private function append(ClozePilotAttempt $attempt, ClozePilotTarget $target, Carbon $at, string $surface): void
    {
        $projection = clone $attempt;
        $projection->exposed_at = $at;
        $nextDay = $at->copy()->setTimezone($attempt->study_time_zone)->addDay()->startOfDay()->utc();
        $projection->separation_until = $at->copy()->addHours(ClozePolicySettings::forTarget($target)['separationHours'])->max($nextDay);
        // Same-attempt playback blocks siblings without becoming a separate preview of this review.
        ClozeExposureEvent::append($projection, $surface.'_audio');
        $attempt->exposed_at = $attempt->exposed_at === null ? $at : $attempt->exposed_at->max($at);
        $attempt->separation_until = $attempt->separation_until === null
            ? $projection->separation_until : $attempt->separation_until->max($projection->separation_until);
        $attempt->saveOrFail();
    }
}
