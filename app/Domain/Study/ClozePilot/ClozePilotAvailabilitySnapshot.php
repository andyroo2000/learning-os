<?php

namespace App\Domain\Study\ClozePilot;

use Illuminate\Support\Collection;

final class ClozePilotAvailabilitySnapshot
{
    private function __construct(
        private readonly Collection $history,
        private readonly Collection $enabledTargets,
    ) {}

    public static function load(array $targetIds): self
    {
        $history = ClozePilotAttempt::query()->whereIn('target_id', $targetIds)
            ->select('target_id', 'card_id')
            ->selectRaw('MAX(exposed_at) AS latest_exposure, MAX(buried_until) AS latest_burial')
            ->selectRaw('MAX(separation_until) AS latest_separation')
            ->selectRaw("MAX(CASE WHEN status = 'preview' OR practice THEN exposed_at END) AS latest_preview")
            ->selectRaw("MAX(CASE WHEN status = 'preview' OR practice THEN separation_until END) AS preview_separation")
            ->groupBy('target_id', 'card_id')->get()->groupBy('target_id');
        $enabledTargets = ClozePilotContext::query()->whereIn('cloze_pilot_contexts.target_id', $targetIds)
            ->whereNull('disabled_at')->join('cloze_pilot_targets', 'cloze_pilot_targets.id', '=', 'cloze_pilot_contexts.target_id')
            ->join('cards', 'cards.id', '=', 'cloze_pilot_targets.production_card_id')
            ->join('decks', 'decks.id', '=', 'cards.deck_id')->whereNull('cards.deleted_at')->whereNull('decks.deleted_at')
            ->select('cloze_pilot_contexts.target_id', 'cards.study_status AS production_status', 'cards.variant_status AS production_progression')
            ->distinct()->get()->keyBy('target_id');

        return new self($history, $enabledTargets);
    }

    public function hasContext(string $targetId): bool
    {
        return $this->enabledTargets->has($targetId);
    }

    public function burial(string $targetId, string $cardId): ?string
    {
        return $this->history->get($targetId, collect())->firstWhere('card_id', $cardId)?->latest_burial;
    }

    public function productionActive(string $targetId): bool
    {
        $target = $this->enabledTargets->get($targetId);

        return $target !== null && $target->production_status !== 'suspended'
            && in_array($target->production_progression, [null, 'available'], true);
    }

    public function siblingExposure(string $targetId, string $cardId): ?string
    {
        $history = $this->history->get($targetId, collect());

        return max($history->where('card_id', '!=', $cardId)->max('latest_exposure'), $history->max('latest_preview'));
    }

    public function separationUntil(string $targetId, string $cardId): ?string
    {
        $history = $this->history->get($targetId, collect());

        return max($history->where('card_id', '!=', $cardId)->max('latest_separation'), $history->max('preview_separation'));
    }
}
