<?php

namespace App\Domain\Study\Support;

use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Models\Card;

final class StudyCardListText
{
    private function __construct() {}

    public static function displayText(Card $card): string
    {
        return self::payloadField($card->prompt_json, ['cueText'])
            ?? self::clozeLabel($card)
            ?? self::payloadField($card->answer_json, [
                'expression',
                'restoredText',
                'meaning',
            ])
            ?? self::stringField($card->front_text)
            ?? 'Untitled card';
    }

    private static function clozeLabel(Card $card): ?string
    {
        // Queue and learning path rows show the same blanks as the review front.
        $front = ($card->getAttributes()['card_type'] ?? null) === CardType::Cloze->value
            ? StudyCardPresentation::fromCard($card)['front']['text']
            : null;

        return $front ?? self::payloadField($card->prompt_json, ['clozeDisplayText', 'clozeText']);
    }

    public static function meaning(Card $card): ?string
    {
        return self::payloadField($card->answer_json, ['meaning', 'sentenceEn'])
            ?? self::payloadField($card->prompt_json, ['cueMeaning'])
            ?? self::stringField($card->back_text);
    }

    /**
     * @param  list<string>  $keys
     */
    private static function payloadField(mixed $payload, array $keys): ?string
    {
        if (! is_array($payload)) {
            return null;
        }

        foreach ($keys as $key) {
            $value = self::stringField($payload[$key] ?? null);

            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    private static function stringField(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
