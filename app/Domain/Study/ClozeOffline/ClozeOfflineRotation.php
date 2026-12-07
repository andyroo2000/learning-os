<?php

namespace App\Domain\Study\ClozeOffline;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\ClozePilot\ClozeContextCycle;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ClozePilotTarget;

final class ClozeOfflineRotation
{
    public static function accept(ClozePilotTarget $target, Card $card, ClozePilotAttempt $attempt): ?string
    {
        if ($card->id !== $target->production_card_id) {
            return null;
        }
        $repeat = self::relearning($card, $attempt);
        if ($repeat !== null) {
            return $repeat === $attempt->context_id ? null : 'rotation_changed';
        }
        $ids = ClozePilotContext::query()->where('target_id', $target->id)->whereNull('disabled_at')->pluck('id')->all();
        $remaining = array_values(array_intersect($target->remaining_context_ids ?? [], $ids));
        $cycle = $target->cycle;
        if ($remaining === []) {
            $cycle++;
            $remaining = ClozeContextCycle::ordered($target->id, $cycle, $ids, $target->last_context_id);
        }
        if (array_shift($remaining) !== $attempt->context_id) {
            return 'rotation_changed';
        }
        $target->cycle = $cycle;
        $target->remaining_context_ids = $remaining;
        $target->last_context_id = $attempt->context_id;
        $target->saveOrFail();

        return null;
    }

    private static function relearning(Card $card, ClozePilotAttempt $attempt): ?string
    {
        if (! in_array($card->study_status, [CardStudyStatus::Learning, CardStudyStatus::Relearning], true)) {
            return null;
        }

        return ClozePilotAttempt::query()->where('card_id', $card->id)->where('status', 'graded')
            ->where('reviewed_at', '>=', $attempt->shown_at->copy()->setTimezone($attempt->study_time_zone)->startOfDay()->utc())
            ->where('reviewed_at', '<', $attempt->shown_at)->orderByDesc('reviewed_at')->orderByDesc('id')->value('context_id');
    }
}
