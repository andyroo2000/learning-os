<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Models\Card;

final class ClozePolicyEligibility
{
    public static function reason(Card $card, ClozePilotTarget $target, ClozePilotAvailabilitySnapshot $snapshot): ?string
    {
        $settings = ClozePolicySettings::forTarget($target);
        $state = $target->policy_state ?? [];
        $role = ClozePolicySettings::role($target, $card->id);
        $active = $settings['enabled'] && $snapshot->productionActive($target->id);
        if ($role === 'production') {
            return self::production($card, $settings, $state, $active);
        }
        if (! $active || in_array($card->id, $settings['keepCardIds'], true)) {
            return null;
        }
        if ($role === 'duplicate_production') {
            return 'duplicate_production_retired';
        }
        if ($settings['path'] === 'keep_both') {
            return null;
        }

        return match ($role) {
            'meaning' => self::meaning($settings, $state, $target->production_activated_at !== null),
            'audio' => self::audio($card, $settings, $state),
            default => null,
        };
    }

    private static function production(Card $card, array $settings, array $state, bool $active): ?string
    {
        if (! $active) {
            return 'production_disabled';
        }
        if ($settings['path'] !== 'recognition_first' || $card->introduced_at !== null) {
            return null;
        }
        $key = match ($settings['unlockAfter']) {
            'guru' => 'recognitionGuru', 'master' => 'recognitionMaster', default => 'recognitionSuccess',
        };

        return ($state[$key] ?? false) ? null : 'recognition_first';
    }

    private static function meaning(array $settings, array $state, bool $activated): ?string
    {
        if (! $activated) {
            return null;
        }
        if (! $settings['replaceMeaning'] || $settings['keepMeaning']) {
            return null;
        }

        return ($state['meaningRetirementEarned'] ?? false) ? 'meaning_retired' : 'meaning_paused';
    }

    private static function audio(Card $card, array $settings, array $state): ?string
    {
        if ($settings['keepListening']) {
            return null;
        }
        if ($settings['replaceAudio'] && ($state['audioRetirementEarned'] ?? false)) {
            return 'audio_retired';
        }
        $awaitingProduction = $settings['path'] === 'production_first' && ! ($state['productionSuccess'] ?? false);
        if ($awaitingProduction && $card->introduced_at === null) {
            return 'production_first';
        }

        return null;
    }
}
