<?php

namespace App\Domain\Study\ClozePilot;

use InvalidArgumentException;
use Normalizer;

// Immutable v1 canonicalization, shared by runtime writes and the v1 backfill.
// Future algorithms must use a new class and an explicit data migration.
final class ClozeWordIdentityV1
{
    public static function key(string $label, ?string $reading, string $sense): ?string
    {
        if ($reading === null || trim($reading) === '') {
            return null;
        }
        $parts = [self::compact($label), mb_convert_kana(self::compact($reading), 'c'), self::normalize($sense)];

        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private static function normalize(string $value): string
    {
        $normalized = Normalizer::normalize($value, Normalizer::FORM_KC);
        if ($normalized === false) {
            throw new InvalidArgumentException('Cloze word identity requires valid Unicode text.');
        }

        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $normalized)));
    }

    private static function compact(string $value): string
    {
        // NFKC converts ideographic/full-width spaces before whitespace is collapsed.
        return str_replace(' ', '', self::normalize($value));
    }
}
