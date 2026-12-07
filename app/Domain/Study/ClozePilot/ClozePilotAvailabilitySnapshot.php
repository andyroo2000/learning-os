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
            ->groupBy('target_id', 'card_id')->get()->groupBy('target_id');
        $enabledTargets = ClozePilotContext::query()->whereIn('target_id', $targetIds)
            ->whereNull('disabled_at')->distinct()->pluck('target_id')->flip();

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

    public function siblingExposure(string $targetId, string $cardId): ?string
    {
        return $this->history->get($targetId, collect())->where('card_id', '!=', $cardId)->max('latest_exposure');
    }
}
