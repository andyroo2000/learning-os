<?php

namespace App\Domain\Study\Support;

use App\Support\Japanese\BracketFurigana;

final class VocabularyTargetReading
{
    private const SEGMENTS = '/([\p{sc=Han}々〆]+)\[([ぁ-ゖァ-ヺー]+)]|./us';

    public static function allows(string $surface, ?string $reading, ?string $expectedReading, ?string $base = null): bool
    {
        if ($base !== null && ! self::sameStem($surface, $base)) {
            return false;
        }

        $readings = self::aligned($surface, $reading, $base);

        return $readings === null || in_array(self::hiragana($expectedReading ?? ''), $readings, true);
    }

    public static function sameStem(string $surface, string $base): bool
    {
        // UniDic can substitute a homophone (帰っ → 返る). Never let its
        // spelling override a different kanji or disambiguate kana by itself.
        $stem = preg_replace('/[ぁ-ゖ]+$/u', '', $surface);

        return $surface === $base || ($stem !== '' && preg_replace('/[ぁ-ゖ]+$/u', '', $base) === $stem);
    }

    /**
     * A missing annotation gives no information. An empty list means the
     * surface occurs only inside larger readings (e.g. 元 in 十元[じゅうげん]).
     *
     * @return list<string>|null
     */
    public static function aligned(string $surface, ?string $reading, ?string $base = null): ?array
    {
        if (! BracketFurigana::needsReading($surface) || ! str_contains($reading ?? '', '[')) {
            return null;
        }

        [$text, $kana, $offsets] = self::segments($reading);
        $start = strpos($text, $surface);
        if ($start === false) {
            return null;
        }

        $readings = [];
        do {
            $end = $start + strlen($surface);
            if (isset($offsets[$start], $offsets[$end])) {
                $spoken = substr($kana, $offsets[$start], $offsets[$end] - $offsets[$start]);
                $readings[] = self::dictionaryReading($surface, $spoken, $base);
            }
            $start = strpos($text, $surface, $end);
        } while ($start !== false);

        return in_array(null, $readings, true) ? null : array_values(array_unique($readings));
    }

    public static function hiragana(string $text): string
    {
        return mb_convert_kana(LearningConceptText::normalize($text), 'c', 'UTF-8');
    }

    /** @return array{string, string, array<int, int>} */
    private static function segments(string $reading): array
    {
        // Only complete annotation boundaries have a corresponding kana offset.
        preg_match_all(self::SEGMENTS, $reading, $segments, PREG_SET_ORDER);
        $offsets = [0 => 0];
        $text = $kana = '';
        foreach ($segments as $segment) {
            $text .= $segment[1] ?? $segment[0];
            $kana .= $segment[2] ?? $segment[0];
            $offsets[strlen($text)] = strlen($kana);
        }

        return [$text, $kana, $offsets];
    }

    private static function dictionaryReading(string $surface, string $spoken, ?string $base): ?string
    {
        if (BracketFurigana::needsReading($spoken)) {
            return null;
        }

        // Keep the annotated stem and replace only inflected okurigana:
        // 注[そそ]いだ → 注ぐ (そそぐ), never the homograph つぐ.
        if ($base !== null && $base !== $surface) {
            preg_match('/[ぁ-ゖ]*$/u', $surface, $ending);
            preg_match('/[ぁ-ゖ]*$/u', $base, $dictionaryEnding);
            $spoken = substr($spoken, 0, strlen($spoken) - strlen($ending[0])).$dictionaryEnding[0];
        }

        return self::hiragana($spoken);
    }
}
