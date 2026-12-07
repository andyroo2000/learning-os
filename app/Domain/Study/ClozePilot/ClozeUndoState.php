<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Flashcards\Support\CardSchedulerState;
use App\Domain\Reviews\Models\CardReviewEvent;
use App\Domain\Reviews\Support\CardReviewStateSnapshot;
use App\Domain\Study\ClozeOffline\ClozeScheduleTransition;
use App\Domain\Study\ClozeOffline\ClozeScheduleValue;

final class ClozeUndoState
{
    public static function preserveManualChanges(Card $card, CardReviewEvent $event, array $before): array
    {
        if ($card->cloze_pilot_target_id === null || ! is_array($event->scheduler_state_after)) {
            return $before;
        }
        $expected = ClozeScheduleTransition::recordedAfter($before, $event->scheduler_state_after, $event->rating->value, $event->reviewed_at);
        $current = CardReviewStateSnapshot::beforeReview($card);
        $patch = ClozeScheduleTransition::manualChanges($expected, $current);
        if (isset($patch['study_status'])) {
            $patch['new_queue_position'] = $current['new_queue_position'];
        }
        if (isset($patch['scheduler_state']) && is_array($patch['scheduler_state'])) {
            $baseline = $before['scheduler_state'] ?? CardSchedulerState::fresh(CardStudyStatus::from($before['study_status']), null, $event->reviewed_at);
            $patch['scheduler_state'] = self::scheduler($baseline, $expected['scheduler_state'], $current['scheduler_state']);
        }

        return [...$before, ...$patch];
    }

    private static function scheduler(array $before, array $expected, array $current): array
    {
        // A manual reset replaces memory state; a due-only edit must not retain the
        // stability/repetition contribution of the grade that is being undone.
        if (($current['reps'] ?? null) === 0 && ($current['last_review'] ?? null) === null) {
            return $current;
        }
        $changes = array_filter($current,
            fn ($value, string $key): bool => ! ClozeScheduleValue::same($value, $expected[$key] ?? null), ARRAY_FILTER_USE_BOTH);

        return [...$before, ...$changes];
    }
}
