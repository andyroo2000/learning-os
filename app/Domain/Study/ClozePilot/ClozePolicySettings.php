<?php

namespace App\Domain\Study\ClozePilot;

final class ClozePolicySettings
{
    public static function forTarget(ClozePilotTarget $target): array
    {
        return self::normalize([...[
            'path' => 'production_first', 'unlockAfter' => 'successful_retrieval',
            'replaceMeaning' => true, 'replaceAudio' => false, 'keepListening' => false,
            'keepMeaning' => false, 'separationHours' => 24, 'enabled' => true, 'roles' => [], 'keepCardIds' => [],
        ], ...($target->policy_settings ?? [])]);
    }

    public static function normalize(array $settings): array
    {
        foreach (['replaceMeaning', 'replaceAudio', 'keepListening', 'keepMeaning', 'enabled'] as $key) {
            if (array_key_exists($key, $settings)) {
                $settings[$key] = (bool) $settings[$key];
            }
        }
        if (isset($settings['separationHours'])) {
            $settings['separationHours'] = (int) $settings['separationHours'];
        }
        if (isset($settings['roles'])) {
            $settings['roles'] = array_change_key_case($settings['roles'], CASE_LOWER);
            ksort($settings['roles']);
        }
        if (array_key_exists('keepCardIds', $settings)) {
            $settings['keepCardIds'] = ClozeCardPracticeOverrides::normalize($settings['keepCardIds']);
        }

        return $settings;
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
