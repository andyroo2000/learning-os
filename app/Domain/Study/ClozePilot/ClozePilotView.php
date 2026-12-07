<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Models\Card;

final class ClozePilotView
{
    public static function target(ClozePilotTarget $target): array
    {
        return [
            'id' => $target->id, 'label' => $target->label, 'sense' => $target->sense,
            'timeZone' => $target->time_zone,
            'cards' => ClozePilotCards::forTarget($target)->map(fn (Card $card): array => [
                'id' => $card->id,
                'kind' => $card->id === $target->production_card_id ? 'production' : 'recognition',
                'dueAt' => $card->due_at?->toJSON(),
                'availableAt' => ClozePilotEligibility::availableAt($card, $target)?->toJSON(),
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
        ];
    }
}
