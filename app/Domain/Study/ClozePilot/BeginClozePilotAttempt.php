<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Models\Card;
use App\Http\Resources\Study\StudyCardSummaryResource;
use Illuminate\Support\Collection;

final class BeginClozePilotAttempt
{
    public function handle(ClozePilotTarget $target): ?ClozePilotAttempt
    {
        $cards = ClozePilotCards::forTarget($target, true)->keyBy('id');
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
        $attempt->card_snapshot = $this->snapshot($card, $context);
        $attempt->state_fingerprint = ClozePilotAttempt::fingerprint($card);
        $attempt->status = 'started';
        ClozeExposure::begin($attempt, $target, $card, $context);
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
            ->whereIn('status', ['started', 'revealed'])->orderBy('id')->first();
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

    private function snapshot(Card $card, ?ClozePilotContext $context): array
    {
        $display = clone $card;
        if ($context !== null) {
            $display->prompt_json = $context->bundle['prompt'];
            $display->answer_json = $context->bundle['answer'];
        }

        return StudyCardSummaryResource::make($display)->resolve();
    }
}
