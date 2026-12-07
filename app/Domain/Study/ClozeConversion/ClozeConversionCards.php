<?php

namespace App\Domain\Study\ClozeConversion;

use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Models\Card;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class ClozeConversionCards
{
    public static function load(int $userId, array $input): Collection
    {
        $ids = ClozeConversionInput::cardIds($input);
        $cards = Card::query()->ownedByActiveDeck($userId)->whereIn('cards.id', $ids)->orderBy('cards.id')->lockForUpdate()->get()->keyBy('id');
        abort_unless($cards->count() === count($ids), 404);
        foreach ($cards as $card) {
            if (! self::matchesRole($card, $input) || $card->cloze_pilot_target_id !== null) {
                throw ValidationException::withMessages(['cards' => 'Choose unconverted cards matching their selected review roles.']);
            }
        }
        self::assertCompletePaths($cards, $userId);

        return $cards;
    }

    private static function matchesRole(Card $card, array $input): bool
    {
        if (in_array($card->id, $input['recognitionCardIds'], true)) {
            return $card->card_type === CardType::Recognition;
        }
        if (in_array($card->id, $input['retireProductionCardIds'], true)) {
            // Older full-sentence production cards keep their original content and
            // schedule; only the reversible duplicate-production policy retires them.
            return in_array($card->card_type, [CardType::Cloze, CardType::Production], true);
        }

        return $card->card_type === CardType::Cloze;
    }

    private static function assertCompletePaths(Collection $cards, int $userId): void
    {
        $groups = $cards->pluck('variant_group_id')->filter()->unique()->values();
        // Membership writers take the same owner lock before inserting or moving cards.
        $outside = Card::query()->ownedByActiveDeck($userId)->whereIn('variant_group_id', $groups)->whereNotIn('cards.id', $cards->keys())->exists();
        if ($outside) {
            throw ValidationException::withMessages(['cards' => 'Include every card from each existing learning path so its remaining stages are not stranded.']);
        }
    }

    public static function snapshot(Collection $cards): array
    {
        return $cards->mapWithKeys(fn (Card $card): array => [$card->id => $card->getRawOriginal()])->all();
    }
}
