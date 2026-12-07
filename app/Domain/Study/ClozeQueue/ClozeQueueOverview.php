<?php

namespace App\Domain\Study\ClozeQueue;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\Models\StudySettings;
use Illuminate\Support\Carbon;

final class ClozeQueueOverview
{
    public static function merge(array $overview, ClozeQueueSnapshot $snapshot, array $input): array
    {
        $now = $input['now'];
        $settings = StudySettings::query()->where('user_id', $input['userId'])->first();
        $ready = $snapshot->ready($now, ['learning', 'review', 'relearning'])
            ->concat($snapshot->ready($now, ['new'], fn (Card $card) => ClozeNewCardEligibility::allows($card, $settings, $now)));
        foreach ($ready as $card) {
            self::addReady($overview, $card);
        }
        foreach ($snapshot->cards as $card) {
            self::addTotals($overview, $card, $snapshot);
        }
        $overview['new_cards_available_today'] = min($overview['new_count'], max(0, $overview['new_cards_per_day'] - $overview['new_cards_introduced_today']));
        $overview['cloze_delayed_count'] = $snapshot->delayed($now)->count();
        $overview['cloze_blocked_count'] = $snapshot->blocked()->count();
        $scheduledIds = $snapshot->cards->filter(fn (Card $card) => $card->study_status->value !== 'new')->keys();
        $next = $snapshot->availability->only($scheduledIds)->filter()->min();
        $overview['next_due_at'] = self::nextDue($overview['next_due_at'], $next);

        return $overview;
    }

    private static function addReady(array &$overview, Card $card): void
    {
        if ($card->study_status->value === 'new') {
            $overview['new_count']++;

            return;
        }
        $overview[$card->failed_at === null ? 'due_count' : 'failed_due_count']++;
    }

    private static function addTotals(array &$overview, Card $card, ClozeQueueSnapshot $snapshot): void
    {
        $overview['total_cards']++;
        $key = match ($card->study_status->value) {
            'learning', 'relearning' => 'learning_count', 'review' => 'review_count',
            'suspended', 'buried' => 'suspended_count', default => null,
        };
        if ($key !== null) {
            $overview[$key]++;
        }
        if ($card->failed_at !== null && $snapshot->availability->get($card->id) !== null) {
            $overview['failed_count']++;
        }
    }

    private static function nextDue(?string $current, ?Carbon $next): ?string
    {
        if ($next === null) {
            return $current;
        }

        return $current === null || $next->lt(Carbon::parse($current)) ? $next->toJSON() : $current;
    }
}
