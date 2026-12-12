<?php

namespace App\Domain\Study\Support;

use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Models\Card;

final class StudyBrowserCardDisplay
{
    private function __construct() {}

    public static function displayTextFor(Card $card): string
    {
        $promptJson = is_array($card->prompt_json) ? $card->prompt_json : [];
        $answerJson = is_array($card->answer_json) ? $card->answer_json : [];

        // Browse identifies the whole sentence, even when a cloze has no separate expression.
        $keys = ($card->getAttributes()['card_type'] ?? null) === CardType::Cloze->value
            ? ['cueText', 'expression', 'restoredText', 'clozeText', 'text']
            : ['cueText', 'expression', 'clozeText', 'text'];
        foreach ($keys as $key) {
            $promptValue = $promptJson[$key] ?? null;
            if (is_string($promptValue) && trim($promptValue) !== '') {
                return trim($promptValue);
            }

            $answerValue = $answerJson[$key] ?? null;
            if (is_string($answerValue) && trim($answerValue) !== '') {
                return trim($answerValue);
            }
        }

        $frontText = trim($card->front_text ?? '');

        return $frontText !== '' ? $frontText : (string) $card->id;
    }
}
