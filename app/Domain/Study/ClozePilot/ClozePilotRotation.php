<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Models\Card;

final class ClozePilotRotation
{
    public static function join(ClozePilotTarget $target, ClozePilotContext $context): void
    {
        $remaining = $target->remaining_context_ids ?? [];
        if (! in_array($context->id, $remaining, true)) {
            $target->remaining_context_ids = [...$remaining, $context->id];
            $target->saveOrFail();
        }
    }

    // Caller holds the owner lock. Selection is persisted before returning a prompt.
    public function next(ClozePilotTarget $target, Card $card): ClozePilotContext
    {
        $contexts = ClozePilotContext::query()->where('target_id', $target->id)
            ->whereNull('disabled_at')->get()->keyBy('id');
        $repeat = $this->relearningContext($target, $card);
        if ($repeat !== null && $contexts->has($repeat)) {
            return $contexts->get($repeat);
        }

        $remaining = array_values(array_intersect($target->remaining_context_ids ?? [], $contexts->keys()->all()));
        if ($remaining === []) {
            $target->cycle++;
            $remaining = $this->cycle($target, $contexts->keys()->all());
        }
        $id = array_shift($remaining);
        $target->remaining_context_ids = $remaining;
        $target->last_context_id = $id;
        $target->saveOrFail();

        return $contexts->get($id);
    }

    private function relearningContext(ClozePilotTarget $target, Card $card): ?string
    {
        if (! in_array($card->study_status, [CardStudyStatus::Learning, CardStudyStatus::Relearning], true)) {
            return null;
        }

        return ClozePilotAttempt::query()->where('target_id', $target->id)->where('card_id', $card->id)
            ->where('reviewed_at', '>=', now()->setTimezone($target->time_zone)->startOfDay()->utc())
            ->where('status', 'graded')->whereExists(function ($query): void {
                $query->selectRaw('1')->from('card_review_events')
                    ->whereColumn('card_review_events.id', 'cloze_pilot_attempts.id');
            })->orderByDesc('reviewed_at')->orderByDesc('id')->value('context_id');
    }

    private function cycle(ClozePilotTarget $target, array $ids): array
    {
        usort($ids, fn (string $a, string $b): int => strcmp(
            hash('sha256', "$target->id:$target->cycle:$a"),
            hash('sha256', "$target->id:$target->cycle:$b"),
        ));
        if (count($ids) > 1 && $ids[0] === $target->last_context_id) {
            [$ids[0], $ids[1]] = [$ids[1], $ids[0]];
        }

        return $ids;
    }
}
