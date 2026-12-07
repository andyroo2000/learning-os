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
            $expected = in_array($card->id, $input['recognitionCardIds'], true) ? CardType::Recognition : CardType::Cloze;
            if ($card->card_type !== $expected || $card->cloze_pilot_target_id !== null) {
                throw ValidationException::withMessages(['cards' => 'Choose unconverted cards matching their selected review roles.']);
            }
        }
        self::assertCompletePaths($cards, $userId);

        return $cards;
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
