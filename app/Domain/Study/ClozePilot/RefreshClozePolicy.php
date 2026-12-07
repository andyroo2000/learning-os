<?php

namespace App\Domain\Study\ClozePilot;

final class RefreshClozePolicy
{
    // The caller owns the target transaction. Undo removes canonical events, not exposure records.
    public function handle(ClozePilotTarget $target, ?ClozePilotAttempt $pendingGrade = null): array
    {
        $contexts = ClozePilotContext::query()->where('target_id', $target->id)->whereNull('disabled_at')->get()->keyBy('id');
        $attempts = ClozePilotAttempt::query()->where('target_id', $target->id)->where('status', 'graded')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('card_review_events')->whereColumn('card_review_events.id', 'cloze_pilot_attempts.id'))
            ->orderBy('reviewed_at')->orderBy('id')->get();
        if ($pendingGrade !== null) {
            $attempts->push($pendingGrade);
        }
        $evidence = new ClozePolicyEvidence($target, $contexts);
        foreach ($attempts as $attempt) {
            $evidence->accept($attempt);
        }
        $target->policy_state = [...$evidence->state(), ...ClozeRecognitionMastery::state($target)];
        $target->saveOrFail();

        return $target->policy_state;
    }
}
