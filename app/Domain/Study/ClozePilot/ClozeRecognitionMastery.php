<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Enums\CardProgressionUnlockRequirement;

final class ClozeRecognitionMastery
{
    public static function state(ClozePilotTarget $target): array
    {
        $cards = ClozePilotCards::forTarget($target)->filter(fn ($card): bool => in_array(ClozePolicySettings::role($target, $card->id), ['audio', 'meaning'], true));

        return [
            'recognitionGuru' => $cards->contains(fn ($card): bool => CardProgressionUnlockRequirement::Guru->isSatisfiedByMastery($card)),
            'recognitionMaster' => $cards->contains(fn ($card): bool => CardProgressionUnlockRequirement::Master->isSatisfiedByMastery($card)),
        ];
    }
}
