<?php

namespace App\Domain\JournalPractice\Support;

use App\Support\Japanese\BracketFurigana;

final class PracticeReadings
{
    public static function validate(string $reading): void
    {
        $plain = preg_replace('/([\p{sc=Han}々〆]+)\[([ぁ-ゖァ-ヺー]+)\]/u', '$1', $reading);
        BracketFurigana::validate($plain, $reading);
    }

    public static function blocks(array $blocks): void
    {
        foreach ($blocks as $block) {
            foreach (['speaker', 'text', 'translation'] as $key) {
                self::validate($block[$key]);
            }
        }
    }

    public static function blockRules(string $key): array
    {
        return [$key => ['present', 'array', 'list', 'max:6'],
            $key.'.*.speaker' => ['present', 'string', 'max:100'],
            $key.'.*.text' => ['required', 'string', 'max:2000'],
            $key.'.*.translation' => ['present', 'string', 'max:2000']];
    }
}
