<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Study\ClozeOffline\ClozeReconciliationHistory;
use App\Domain\Study\ClozeOffline\ReconcileClozeExposures;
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
            // Same-attempt playback blocks siblings without priming its own review.
            ClozeTimedExposure::append($attempt, $target, $at, $input['surface'].'_audio');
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
}
