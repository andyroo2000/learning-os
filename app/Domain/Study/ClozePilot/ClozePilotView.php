<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Models\Card;
use Illuminate\Support\Collection;

final class ClozePilotView
{
    public static function targets(Collection $targets, int $userId): array
    {
        $ids = $targets->modelKeys();
        $snapshot = ClozePilotAvailabilitySnapshot::load($ids);
        $query = Card::query()->ownedByActiveDeck($userId)
            ->whereIn('cards.cloze_pilot_target_id', $ids)->orderBy('cards.id');
        $cards = ClozeSourceAvailability::select($query)->get()->groupBy('cloze_pilot_target_id');

        return $targets->map(fn (ClozePilotTarget $target): array => self::target(
            $target, $snapshot, $cards->get($target->id, collect()),
        ))->all();
    }

    public static function target(ClozePilotTarget $target, ?ClozePilotAvailabilitySnapshot $snapshot = null, ?Collection $cards = null): array
    {
        $snapshot ??= ClozePilotAvailabilitySnapshot::load([$target->id]);
        $cards ??= ClozePilotCards::forTarget($target);

        return [
            'id' => $target->id, 'label' => $target->label, 'reading' => $target->word_reading, 'sense' => $target->sense,
            'timeZone' => $target->time_zone,
            'policy' => ClozePolicySettings::forTarget($target), 'policyVersion' => $target->policy_version,
            'evidence' => $target->policy_state ?? [],
            'cards' => $cards->map(fn (Card $card): array => [
                'id' => $card->id,
                'kind' => $card->id === $target->production_card_id ? 'production' : 'recognition',
                'dueAt' => $card->due_at?->toJSON(),
                'role' => ClozePolicySettings::role($target, $card->id),
                'policyReason' => ClozePolicyEligibility::reason($card, $target, $snapshot),
                'availableAt' => ClozePilotEligibility::availableAt($card, $target, $snapshot)?->toJSON(),
            ])->values()->all(),
        ];
    }

    public static function attempt(?ClozePilotAttempt $attempt): ?array
    {
        if ($attempt === null) {
            return null;
        }

        return [
            'id' => $attempt->id, 'contextId' => $attempt->context_id,
            'status' => $attempt->status, 'card' => $attempt->card_snapshot,
            'primed' => $attempt->primed, 'practice' => $attempt->practice,
            'initialLearning' => (bool) $attempt->initial_learning,
        ];
    }
}
