<?php

namespace App\Domain\Study\Support;

final class StudyClozeRuby
{
    public static function maskedRuby(?string $display, ?string $restored, ?string $ruby): ?string
    {
        if (! self::hasMaskInputs($display, $restored, $ruby)) {
            return null;
        }
        if (substr_count($display, '[...]') !== 1) {
            return null;
        }

        [$prefix, $suffix] = explode('[...]', $display, 2);
        if (! str_starts_with($restored, $prefix) || ! str_ends_with($restored, $suffix)) {
            return null;
        }

        // Both editors use the sentence's spacing. Imported readings often insert
        // extra spaces between words, so index the annotations without whitespace.
        $plain = StudyRubyText::withoutWhitespace($restored);
        if (StudyRubyText::withoutWhitespace(StudyRubyText::rubyPlainText($ruby)) !== $plain) {
            return null;
        }
        $start = mb_strlen(StudyRubyText::withoutWhitespace($prefix));
        $end = mb_strlen($plain) - mb_strlen(StudyRubyText::withoutWhitespace($suffix));
        if ($start >= $end) {
            return null;
        }

        $annotations = StudyRubyText::annotations($ruby);

        return self::annotate($prefix, 0, $annotations).'[...]'.self::annotate($suffix, $end, $annotations);
    }

    private static function hasMaskInputs(?string $display, ?string $restored, ?string $ruby): bool
    {
        return $display !== null && $restored !== null && $ruby !== null && StudyRubyText::hasRuby($ruby);
    }

    /** @param array<int, array{base:string, reading:string}> $annotations */
    private static function annotate(string $text, int $position, array $annotations): string
    {
        $result = '';
        foreach (mb_str_split($text) as $character) {
            $result .= $character;
            if (StudyRubyText::withoutWhitespace($character) === '') {
                continue;
            }
            $position++;
            $annotation = $annotations[$position] ?? null;
            // A cut through a compound must never show the full word's pronunciation.
            if ($annotation !== null && str_ends_with($result, $annotation['base'])) {
                $result .= '['.$annotation['reading'].']';
            }
        }

        return $result;
    }
}
