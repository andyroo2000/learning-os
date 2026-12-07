<?php

namespace App\Domain\Study\ClozePilot;

final class ClozePolicySettings
{
    public static function forTarget(ClozePilotTarget $target): array
    {
        return [...[
            'path' => 'production_first', 'unlockAfter' => 'successful_retrieval',
            'replaceMeaning' => true, 'replaceAudio' => false, 'keepListening' => false,
            'keepMeaning' => false, 'separationHours' => 24, 'enabled' => true, 'roles' => [],
        ], ...($target->policy_settings ?? [])];
    }

    public static function role(ClozePilotTarget $target, string $cardId): string
    {
        if ($target->production_card_id === $cardId) {
            return 'production';
        }

        // Existing independent sentence exercises are protected until explicitly classified.
        return self::forTarget($target)['roles'][$cardId] ?? 'comprehension';
    }
}
