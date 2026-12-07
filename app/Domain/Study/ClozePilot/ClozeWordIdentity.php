<?php

namespace App\Domain\Study\ClozePilot;

final class ClozeWordIdentity
{
    public static function key(string $label, ?string $reading, string $sense): ?string
    {
        return ClozeWordIdentityV1::key($label, $reading, $sense);
    }

    public static function assertAvailable(int $userId, array $definition): void
    {
        $key = self::key($definition['label'], $definition['reading'], $definition['sense']);
        if (ClozePilotTarget::query()->where('user_id', $userId)->where('word_identity_key', $key)->exists()) {
            throw new ClozePilotConflict('word_already_converted', 'This word, reading and meaning already have a production schedule. Add contexts to the existing word instead.');
        }
    }
}
