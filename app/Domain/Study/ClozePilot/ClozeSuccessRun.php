<?php

namespace App\Domain\Study\ClozePilot;

use Illuminate\Support\Carbon;

final class ClozeSuccessRun
{
    private array $days = [];

    public bool $hasSuccess = false;

    public function accept(ClozePilotAttempt $attempt, bool $validContext = true): void
    {
        if (! $attempt->isIndependentRetrieval()) {
            return;
        }
        if ($attempt->grade === 'again') {
            $this->days = [];

            return;
        }
        if (! in_array($attempt->grade, ['hard', 'good', 'easy'], true) || ! $validContext) {
            return;
        }
        $this->hasSuccess = true;
        if (! $this->eligible($attempt)) {
            return;
        }
        $this->days[$attempt->study_day] ??= $attempt;
    }

    private function eligible(ClozePilotAttempt $attempt): bool
    {
        return $attempt->study_day !== null && ! $attempt->same_day_relearning
            && in_array($attempt->grade, ['hard', 'good', 'easy'], true);
    }

    public function snapshot(): array
    {
        $reviews = array_values($this->days);
        $last = $reviews === [] ? null : end($reviews);

        return ['dayCount' => count($reviews),
            'contextIds' => array_values(array_unique(array_filter(array_map(fn ($attempt) => $attempt->context_id, $reviews)))),
            'firstReviewedAt' => ($reviews[0] ?? null)?->reviewed_at?->toJSON(),
            'lastReviewedAt' => $last?->reviewed_at?->toJSON(), 'lastStudyDay' => $last?->study_day];
    }

    public function continuation(): array
    {
        return [...$this->snapshot(), 'hasSuccess' => $this->hasSuccess, 'hasListeningGap' => $this->hasListeningGap()];
    }

    private function hasListeningGap(): bool
    {
        foreach ($this->days as $attempt) {
            $previous = $attempt->previous_family_exposed_at;
            if ($previous !== null && $previous->copy()->addDays(7)->lte($attempt->reviewed_at)) {
                return true;
            }
        }

        return false;
    }

    public function diverse(): bool
    {
        $contexts = array_unique(array_map(fn (ClozePilotAttempt $attempt): ?string => $attempt->context_id, $this->days));

        return count($this->days) >= 2 && count(array_filter($contexts)) >= 2;
    }

    public function productionReady(): bool
    {
        if (count($this->days) < 3 || ! $this->diverse()) {
            return false;
        }
        $reviews = array_values($this->days);

        return $reviews[0]->reviewed_at->copy()->addDays(7)->lte(end($reviews)->reviewed_at);
    }

    public function listeningReady(?Carbon $activatedAt): bool
    {
        if ($activatedAt === null || count($this->days) < 3) {
            return false;
        }
        $reviews = array_values($this->days);
        if (end($reviews)->reviewed_at->lte($activatedAt)) {
            return false;
        }

        return $this->hasListeningGap();
    }
}
