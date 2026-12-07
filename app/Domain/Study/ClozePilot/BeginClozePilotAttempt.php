<?php

namespace App\Domain\Study\ClozePilot;

use Illuminate\Support\Collection;

final class BeginClozePilotAttempt
{
    public function handle(ClozePilotTarget $target, ?string $cardId = null): ?ClozePilotAttempt
    {
        $cards = ClozePilotCards::forTarget($target, true)->keyBy('id');
        if ($cardId !== null) {
            abort_unless($cards->has($cardId), 404);
            $cards = $cards->only([$cardId])->keyBy('id');
        }
        $pending = $this->resume($target, $cards);
        if ($pending !== null) {
            return $pending;
        }
        $card = ClozePilotCards::due($target, $cards);
        if ($card === null) {
            return null;
        }

        $context = $card->id === $target->production_card_id
            ? app(ClozePilotRotation::class)->next($target, $card) : null;
        $attempt = new ClozePilotAttempt;
        $attempt->target_id = $target->id;
        $attempt->card_id = $card->id;
        $attempt->context_id = $context?->id;
        $attempt->context_revision = $context?->revision;
        $attempt->card_snapshot = ClozeAttemptPresentation::snapshot($card, $context);
        $attempt->state_fingerprint = ClozePilotAttempt::fingerprint($card);
        $attempt->status = 'started';
        $attempt->evidence_version = $context?->evidence_version;
        ClozeExposure::begin($attempt, $target, $card);
        $attempt->saveOrFail();
        if ($context !== null && $target->production_activated_at === null) {
            $target->production_activated_at = now();
            $target->saveOrFail();
        }

        return $attempt;
    }

    private function resume(ClozePilotTarget $target, Collection $cards): ?ClozePilotAttempt
    {
        $pending = ClozePilotAttempt::query()->where('target_id', $target->id)
            ->whereIn('card_id', $cards->keys())->whereNull('offline_lease_id')->whereIn('status', ['started', 'revealed'])->where('practice', false)->orderBy('id')->first();
        if ($pending === null) {
            return null;
        }
        $card = $cards->get($pending->card_id);
        if ($card === null || $pending->state_fingerprint !== ClozePilotAttempt::fingerprint($card)) {
            $pending->status = 'stale';
            $pending->saveOrFail();

            return null;
        }
        // Resuming displays the same frozen context, but is a fresh exposure.
        $pending->primed = $pending->primed || ClozeExposure::interveningPreview($pending);
        ClozeExposure::record($pending, $target);
        $pending->saveOrFail();

        return $pending;
    }
}
