<?php

namespace App\Domain\Study\ClozeConversion;

use Illuminate\Support\Carbon;

final class ClozeConversionView
{
    public static function plan(ClozeConversionPlan $plan): array
    {
        return ['id' => $plan->id, 'appliedAt' => $plan->applied_at?->toJSON(), 'targetId' => $plan->target_id,
            'definition' => $plan->input, 'cards' => array_map(self::card(...), array_values($plan->before_cards))];
    }

    private static function card(array $card): array
    {
        return ['id' => $card['id'], 'cardType' => $card['card_type'], 'studyStatus' => $card['study_status'],
            'dueAt' => self::timestamp($card['due_at']), 'introducedAt' => self::timestamp($card['introduced_at']),
            'lastReviewedAt' => self::timestamp($card['last_reviewed_at']),
            'bookPileId' => $card['book_pile_id'], 'chapterId' => $card['book_chapter_id'],
            'learningPathId' => $card['variant_group_id'], 'cohortId' => $card['introduction_cohort_id']];
    }

    private static function timestamp(?string $value): ?string
    {
        return $value === null ? null : Carbon::parse($value, 'UTC')->toJSON();
    }
}
