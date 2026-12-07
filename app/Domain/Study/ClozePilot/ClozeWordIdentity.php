<?php

namespace App\Domain\Study\ClozePilot;

use Normalizer;

final class ClozeWordIdentity
{
    // Version 1 is also used to backfill existing identities. Changes require a new migration.
    public static function key(string $label, ?string $reading, string $sense): ?string
    {
        if ($reading === null || trim($reading) === '') {
            return null; // Early pilot targets did not collect a word reading.
        }
        $parts = [self::compact($label), mb_convert_kana(self::compact($reading), 'c'), self::normalize($sense)];

        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public static function assertAvailable(int $userId, array $definition): void
    {
        $key = self::key($definition['label'], $definition['reading'], $definition['sense']);
        if (ClozePilotTarget::query()->where('user_id', $userId)->where('word_identity_key', $key)->exists()) {
            throw new ClozePilotConflict('word_already_converted', 'This word, reading and meaning already have a production schedule. Add contexts to the existing word instead.');
        }
    }

    private static function normalize(string $value): string
    {
        $normalized = Normalizer::normalize($value, Normalizer::FORM_KC);

        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $normalized === false ? $value : $normalized)));
    }

    private static function compact(string $value): string
    {
        return str_replace(' ', '', self::normalize($value));
    }
}
