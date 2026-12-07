<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Models\Card;
use Illuminate\Support\Carbon;

final class ClozeSameDayRelearning
{
    public static function forCard(Card $card, Carbon $shownAt, string $timeZone): bool
    {
        if (! in_array($card->study_status, [CardStudyStatus::Learning, CardStudyStatus::Relearning], true)) {
            return false;
        }

        return $card->last_reviewed_at?->copy()->setTimezone($timeZone)->toDateString()
            === $shownAt->copy()->setTimezone($timeZone)->toDateString();
    }
}
