<?php

namespace App\Domain\Study\ClozeOffline;

use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotCards;
use App\Domain\Study\ClozePilot\ClozePilotConflict;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use Illuminate\Support\Carbon;

final class SyncClozeOfflineEvent
{
    public function __construct(private readonly ReconcileClozeExposures $reconcile, private readonly GradeOfflineClozeAttempt $grade) {}

    // The controller holds the owner lock through exposures, canonical review repair and receipt persistence.
    public function handle(ClozeOfflineLease $lease, ClozePilotTarget $target, array $input): array
    {
        abort_unless($lease->target_id === $target->id && $lease->user_id === $target->user_id, 404);
        if (($lease->snapshot['version'] ?? null) !== 1) {
            throw new ClozePilotConflict('offline_bundle_version', 'Prepare a new offline bundle with this app version.');
        }
        $input = ClozeOfflineInput::validate($input);
        $existing = ClozeOfflineReceiptIdentity::existing($lease, $input);
        if ($existing !== null) {
            return $existing->outcome;
        }
        ClozeOfflineWindow::validate($lease, $input);
        $cards = ClozePilotCards::forTarget($target, true)->keyBy('id');
        abort_unless($cards->has($input['cardId']), 404);
        $attempt = ClozeOfflineAttempt::prepare($lease, $input);
        $alreadyGraded = $attempt->reviewed_at !== null;
        $effective = ClozeOfflineAttempt::mergePhases($attempt, $input);
        $this->applyInput($attempt, $effective);
        RecordOfflineClozeExposure::handle($attempt, $target, $effective);
        $attempt->saveOrFail();
        $history = ClozeReconciliationHistory::load($target, $lease);
        $invalidated = $this->reconcile->handle($target, $history);
        $attempt->refresh();
        $reason = null;
        if ($attempt->reviewed_at !== null && ! $alreadyGraded) {
            $this->applyHistory($attempt, $history);
            $reason = $this->grade->handle($lease, $target, $cards->get($input['cardId'])->fresh(), $attempt);
        }
        $history->attempts->put($attempt->id, $attempt);
        if ($attempt->practice) {
            $invalidated = array_values(array_unique([...$invalidated, ...$this->reconcile->handle($target, $history)]));
        }
        $attempt->refresh();
        $outcome = ['attemptId' => $attempt->id, 'status' => $attempt->status, 'reason' => $reason,
            'invalidatedReviewIds' => $invalidated];
        ClozeOfflineReceiptIdentity::save($lease, $input, $outcome);

        return $outcome;
    }

    private function applyInput(ClozePilotAttempt $attempt, array $input): void
    {
        $attempt->offline_input = $input;
        $attempt->revealed_at = $input['revealedAt'] === null ? null : Carbon::parse($input['revealedAt']);
        $attempt->reviewed_at = $input['reviewedAt'] === null ? null : Carbon::parse($input['reviewedAt']);
        $attempt->grade = $input['rating'];
        $attempt->study_day = $attempt->reviewed_at?->copy()->setTimezone($input['timeZone'])->toDateString();
        if (in_array($input['kind'], ['preview', 'audio'], true)) {
            $attempt->status = 'preview';
            $attempt->card_snapshot = [];
        } elseif ($attempt->status === 'started' && $attempt->revealed_at !== null) {
            $attempt->status = 'revealed';
        }
    }

    private function applyHistory(ClozePilotAttempt $attempt, ClozeReconciliationHistory $history): void
    {
        $attempt->primed = $history->exposures->primes($attempt);
        $attempt->previous_family_exposed_at = $history->exposures->previous($attempt);
    }
}
