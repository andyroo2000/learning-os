<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Models\Card;
use Illuminate\Support\Carbon;

final class ClozeIntervalCap
{
    public function apply(Card $card, array $schedule, Carbon $reviewedAt): array
    {
        if ($card->cloze_pilot_target_id === null) {
            return $schedule;
        }
        $target = ClozePilotTarget::query()->find($card->cloze_pilot_target_id);
        if (! $this->needed($target, $card)) {
            return $schedule;
        }
        $limit = $reviewedAt->copy()->addDays(7);
        if ($schedule['dueAt']->lte($limit)) {
            return $schedule;
        }
        ClozePilotAttempt::query()->where('card_id', $card->id)->where('status', 'grading')->update([
            'interval_cap' => json_encode(['originalDueAt' => $schedule['dueAt']->toJSON(), 'dueAt' => $limit->toJSON(), 'days' => 7], JSON_THROW_ON_ERROR),
        ]);
        $schedule['dueAt'] = $limit;
        $schedule['schedulerState']['due'] = $limit->toJSON();
        $schedule['schedulerState']['scheduled_days'] = 7;

        return $schedule;
    }

    private function needed(?ClozePilotTarget $target, Card $card): bool
    {
        if ($target === null || $target->production_card_id !== $card->id) {
            return false;
        }
        $state = $target->policy_state ?? [];

        return ($state['usableContexts'] ?? 0) >= 2 && ! ($state['diverse'] ?? false);
    }
}
