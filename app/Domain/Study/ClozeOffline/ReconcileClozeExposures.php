<?php

namespace App\Domain\Study\ClozeOffline;

use App\Domain\Reviews\Models\CardReviewEvent;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotCards;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozePilot\ClozePolicyEvidence;
use App\Domain\Study\ClozePilot\RefreshClozePolicy;
use Illuminate\Support\Collection;

final class ReconcileClozeExposures
{
    public function __construct(private readonly ReplayClozeCardReviews $replay, private readonly RefreshClozePolicy $policy) {}

    public function handle(ClozePilotTarget $target, ClozeReconciliationHistory $history): array
    {
        $attempts = $history->attempts;
        $reviews = $history->reviews;
        $classification = $this->reclassify($attempts, $reviews, $history->exposures);
        $changed = $classification['invalidated'];
        if ($changed === []) {
            if ($classification['evidenceChanged']) {
                $this->policy->handle($target);
            }

            return [];
        }
        $this->refreshCaps($target, $attempts);
        $affected = $attempts->only($changed)->pluck('card_id')->push($target->production_card_id)->unique();
        $cards = ClozePilotCards::forTarget($target, true)->whereIn('id', $affected)->values();
        $cards->load('deck');
        // Include ordinary reviews made while a target was disabled, preserving their chronology too.
        $allReviews = CardReviewEvent::query()->whereIn('card_id', $cards->modelKeys())
            ->where('reviewed_at', '>=', $reviews->first()->reviewed_at)->orderBy('reviewed_at')->orderBy('id')->get()->groupBy('card_id');
        foreach ($cards as $card) {
            $cardReviews = $allReviews->get($card->id, collect())->values();
            $this->replay->handle($card, $cardReviews, $attempts);
        }
        foreach ($changed as $id) {
            $reviews->forget($id);
        }
        $this->policy->handle($target);

        return $changed;
    }

    private function reclassify(Collection $attempts, Collection $reviews, ClozeExposureHistory $history): array
    {
        $changed = [];
        $evidenceChanged = false;
        foreach ($attempts as $attempt) {
            if (! $reviews->has($attempt->id)) {
                continue;
            }
            $attempt->previous_family_exposed_at = $history->previous($attempt);
            $evidenceChanged = $evidenceChanged || $attempt->isDirty('previous_family_exposed_at');
            $attempt->saveOrFail();
            if (! $history->primes($attempt)) {
                continue;
            }
            $attempt->primed = true;
            $attempt->practice = true;
            $attempt->status = 'practice';
            $attempt->saveOrFail();
            $changed[] = $attempt->id;
        }

        return ['invalidated' => $changed, 'evidenceChanged' => $evidenceChanged];
    }

    private function refreshCaps(ClozePilotTarget $target, Collection $attempts): void
    {
        $contexts = ClozePilotContext::query()->where('target_id', $target->id)->whereNull('disabled_at')->get()->keyBy('id');
        $evidence = new ClozePolicyEvidence($target, $contexts);
        // Only invalidation needs lifetime evidence to reconstruct the cap before the affected window.
        $canonical = ClozePilotAttempt::query()->where('target_id', $target->id)->where('status', 'graded')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('card_review_events')->whereColumn('card_review_events.id', 'cloze_pilot_attempts.id'))
            ->orderBy('reviewed_at')->orderBy('id')->get();
        foreach ($canonical as $attempt) {
            $evidence->accept($attempt);
            if ($attempt->card_id === $target->production_card_id) {
                $state = $evidence->state();
                $capped = $state['usableContexts'] >= 2 && ! $state['diverse'];
                $attempt->interval_cap = $capped ? ($attempt->interval_cap ?? ['days' => 7]) : null;
                if ($attempt->isDirty('interval_cap')) {
                    $attempt->saveOrFail();
                }
                $attempts->put($attempt->id, $attempt);
            }
        }
    }
}
