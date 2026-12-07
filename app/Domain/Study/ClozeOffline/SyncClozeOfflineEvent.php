<?php

namespace App\Domain\Study\ClozeOffline;

use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotCards;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class SyncClozeOfflineEvent
{
    public function __construct(private readonly ReconcileClozeExposures $reconcile, private readonly GradeOfflineClozeAttempt $grade) {}

    // The controller holds the owner lock through exposures, canonical review repair and receipt persistence.
    public function handle(ClozeOfflineLease $lease, ClozePilotTarget $target, array $input): array
    {
        abort_unless($lease->target_id === $target->id && $lease->user_id === $target->user_id, 404);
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
        $this->applyInput($attempt, $input);
        RecordOfflineClozeExposure::handle($attempt, $target, $input);
        $attempt->saveOrFail();
        $invalidated = $this->reconcile->handle($target);
        $attempt->refresh();
        $reason = null;
        if ($attempt->reviewed_at !== null && ! $alreadyGraded) {
            $this->applyHistory($attempt, $target);
            $reason = $this->grade->handle($lease, $target, $cards->get($input['cardId'])->fresh(), $attempt);
        }
        $invalidated = array_values(array_unique([...$invalidated, ...$this->reconcile->handle($target)]));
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

    private function applyHistory(ClozePilotAttempt $attempt, ClozePilotTarget $target): void
    {
        $history = new ClozeExposureHistory(DB::table('cloze_exposure_events')->where('target_id', $target->id)->get(),
            ClozePilotAttempt::query()->where('target_id', $target->id)->get()->keyBy('id'));
        $attempt->primed = $history->primes($attempt);
        $attempt->previous_family_exposed_at = $history->previous($attempt);
    }
}
