<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\Support\StudyPileQueue;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

final class ClozeSourceAvailability
{
    public static function select(Builder $query): Builder
    {
        return $query->selectRaw('CASE WHEN '.StudyPileQueue::eligibilitySql().' THEN 1 ELSE 0 END AS cloze_source_active');
    }

    public static function allows(Card $card): bool
    {
        if ($card->introduced_at !== null || $card->book_pile_id === null) {
            return true;
        }
        if (array_key_exists('cloze_source_active', $card->getAttributes())) {
            return (bool) $card->getAttribute('cloze_source_active');
        }

        throw new LogicException('Load source availability with ClozeSourceAvailability::select before evaluating cards.');
    }
}
