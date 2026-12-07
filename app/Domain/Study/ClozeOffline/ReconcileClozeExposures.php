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
use Illuminate\Support\Facades\DB;

final class ReconcileClozeExposures
{
    public function __construct(private readonly ReplayClozeCardReviews $replay, private readonly RefreshClozePolicy $policy) {}

    public function handle(ClozePilotTarget $target): array
    {
        $attempts = ClozePilotAttempt::query()->where('target_id', $target->id)->orderBy('reviewed_at')->orderBy('id')->get()->keyBy('id');
        $ledger = DB::table('cloze_exposure_events')->where('target_id', $target->id)->get();
        $history = new ClozeExposureHistory($ledger, $attempts);
        $reviews = CardReviewEvent::query()->whereIn('id', $attempts->keys())->orderBy('reviewed_at')->orderBy('id')->get()->keyBy('id');
        $changed = $this->reclassify($attempts, $reviews, $history);
        if ($changed === []) {
            $this->policy->handle($target);

            return [];
        }
        $this->refreshCaps($target, $attempts, $reviews);
        $cards = ClozePilotCards::forTarget($target, true);
        $cards->load('deck');
        // Include ordinary reviews made while a target was disabled, preserving their chronology too.
        $allReviews = CardReviewEvent::query()->whereIn('card_id', $cards->modelKeys())
            ->where('reviewed_at', '>=', $reviews->first()->reviewed_at)->orderBy('reviewed_at')->orderBy('id')->get();
        foreach ($cards as $card) {
            $cardReviews = $allReviews->where('card_id', $card->id)->values();
            $this->replay->handle($card, $cardReviews, $attempts);
        }
        $this->policy->handle($target);

        return $changed;
    }

    private function reclassify(Collection $attempts, Collection $reviews, ClozeExposureHistory $history): array
    {
        $changed = [];
        foreach ($attempts as $attempt) {
            if (! $reviews->has($attempt->id)) {
                continue;
            }
            $attempt->previous_family_exposed_at = $history->previous($attempt);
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

        return $changed;
    }

    private function refreshCaps(ClozePilotTarget $target, Collection $attempts, Collection $reviews): void
    {
        $contexts = ClozePilotContext::query()->where('target_id', $target->id)->whereNull('disabled_at')->get()->keyBy('id');
        $evidence = new ClozePolicyEvidence($target, $contexts);
        foreach ($attempts as $attempt) {
            if (! $reviews->has($attempt->id)) {
                continue;
            }
            if ($attempt->practice || $attempt->primed) {
                continue;
            }
            $evidence->accept($attempt);
            if ($attempt->card_id === $target->production_card_id) {
                $state = $evidence->state();
                $attempt->interval_cap = $state['usableContexts'] >= 2 && ! $state['diverse'] ? ['days' => 7] : null;
                $attempt->saveOrFail();
            }
        }
    }
}
