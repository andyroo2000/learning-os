<?php

namespace App\Domain\Study\Support;

final class StudyRubyText
{
    public static function hasRuby(string $value): bool
    {
        return preg_match('/[\x{3400}-\x{4dbf}\x{4e00}-\x{9fff}\x{f900}-\x{faff}々\x{3040}-\x{30ff}]+\[(?!\.\.\.\])[^\]]+]/u', $value) === 1;
    }

    public static function rubyPlainText(string $value): string
    {
        return preg_replace(
            '/([\x{3400}-\x{4dbf}\x{4e00}-\x{9fff}\x{f900}-\x{faff}々\x{3040}-\x{30ff}]+)\[(?!\.\.\.\])[^\]]+]/u',
            '$1',
            $value,
        ) ?? $value;
    }

    public static function withoutWhitespace(string $value): string
    {
        return preg_replace('/\s+/u', '', $value) ?? $value;
    }

    /**
     * Group a reading with its kanji, excluding adjoining kana such as the
     * particle in を散歩[さんぽ]. Key each annotation by its exclusive end.
     *
     * @return array<int, array{base:string, reading:string}>
     */
    public static function annotations(string $ruby): array
    {
        preg_match_all('/([\x{3400}-\x{4dbf}\x{4e00}-\x{9fff}\x{f900}-\x{faff}々\x{3040}-\x{30ff}]+)\[(?!\.\.\.\])([^\]]+)]/u',
            $ruby, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $annotations = [];
        $position = 0;
        $cursor = 0;
        foreach ($matches as [[$markup, $offset], [$word], [$reading]]) {
            $gap = substr($ruby, $cursor, $offset - $cursor);
            $position += mb_strlen(self::withoutWhitespace($gap)) + mb_strlen($word);
            [$prefix, $base, $suffix] = self::splitBase($word);
            $annotations[$position - mb_strlen($suffix)] = [
                'base' => $base,
                'reading' => self::readingForBase($reading, $prefix, $suffix),
            ];
            $cursor = $offset + strlen($markup);
        }

        return $annotations;
    }

    /** @return array{string, string, string} */
    private static function splitBase(string $word): array
    {
        $kana = '[\x{3040}-\x{30ff}]';
        if (preg_match("/^($kana*+)(.+?)($kana*)$/u", $word, $parts) !== 1) {
            return ['', $word, ''];
        }

        return [$parts[1], $parts[2], $parts[3]];
    }

    private static function readingForBase(string $reading, string $prefix, string $suffix): string
    {
        $clean = self::withoutWhitespace($reading);
        $particles = ['は', 'が', 'を', 'に', 'へ', 'で', 'と', 'も', 'の', 'や', 'か', 'ね', 'よ'];
        if (! in_array($prefix, $particles, true) && str_starts_with($clean, $prefix)) {
            $clean = substr($clean, strlen($prefix));
        }
        if ($suffix !== '' && str_ends_with($clean, $suffix)) {
            $clean = substr($clean, 0, -strlen($suffix));
        }

        return $clean === '' ? self::withoutWhitespace($reading) : $clean;
    }
}
