<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Models\Card;
use App\Http\Resources\Study\StudyCardSummaryResource;

final class ClozeAttemptPresentation
{
    public static function snapshot(Card $card, ?ClozePilotContext $context): array
    {
        $display = clone $card;
        if ($context !== null) {
            $display->prompt_json = $context->bundle['prompt'];
            $display->answer_json = $context->bundle['answer'];
        }

        return StudyCardSummaryResource::make($display)->resolve();
    }
}
