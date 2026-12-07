<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Models\Card;
use Illuminate\Support\Carbon;

final class ClozeIntervalCap
{
    public static function prepare(ClozePilotTarget $target, ClozePilotAttempt $attempt): void
    {
        $state = $target->policy_state ?? [];
        if (($state['usableContexts'] ?? 0) >= 2 && ! ($state['diverse'] ?? false)) {
            $attempt->interval_cap = ['days' => 7];
            $attempt->saveOrFail();
        }
    }

    public function apply(Card $card, array $schedule, Carbon $reviewedAt, ?string $reviewEventId = null): array
    {
        if ($card->cloze_pilot_target_id === null || $card->card_type !== CardType::Cloze) {
            return $schedule;
        }
        // Only the live owner-locked grade may apply its frozen decision. Existing event
        // retries return stored snapshots; legacy/out-of-order writers never infer a new cap.
        $attempt = ClozePilotAttempt::query()->whereKey($reviewEventId)->where('card_id', $card->id)
            ->where('status', 'grading')->first();
        if (($attempt?->interval_cap['days'] ?? null) !== 7) {
            return $schedule;
        }
        $limit = $reviewedAt->copy()->addDays(7);
        if ($schedule['dueAt']->lte($limit)) {
            return $schedule;
        }
        $attempt->interval_cap = ['originalDueAt' => $schedule['dueAt']->toJSON(), 'dueAt' => $limit->toJSON(), 'days' => 7];
        $attempt->saveOrFail();
        $schedule['dueAt'] = $limit;
        $schedule['schedulerState']['due'] = $limit->toJSON();
        $schedule['schedulerState']['scheduled_days'] = 7;

        return $schedule;
    }
}
