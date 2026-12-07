<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Models\Card;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

final class ClozePilotCards
{
    public static function forTarget(ClozePilotTarget $target, bool $lock = false): Collection
    {
        // Write callers must enter through ClozePilotAccess (owner lock before card locks).
        if ($lock && DB::transactionLevel() < 1) {
            throw new LogicException('Pilot card locks require an active transaction.');
        }

        $query = Card::query()->ownedByActiveDeck($target->user_id)
            ->where('cards.cloze_pilot_target_id', $target->id)->orderBy('cards.id')
            ->when($lock, fn ($query) => $query->lockForUpdate());

        return ClozeSourceAvailability::select($query)->get();
    }

    public static function due(ClozePilotTarget $target, Collection $cards): ?Card
    {
        $snapshot = ClozePilotAvailabilitySnapshot::load([$target->id]);

        return $cards->filter(function (Card $card) use ($target, $snapshot): bool {
            $available = ClozePilotEligibility::availableAt($card, $target, $snapshot);

            return $available !== null && $available->lte(now());
        })->sortBy(fn (Card $card): string => implode(':', [
            $card->due_at?->format('YmdHisv') ?? '00000000000000000',
            $card->id === $target->production_card_id ? '0' : '1', $card->id,
        ]))->first();
    }
}
