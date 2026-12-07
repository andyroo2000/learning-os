<?php

namespace App\Domain\Study\ClozeQueue;

use App\Domain\Flashcards\Models\Card;
use Illuminate\Support\Collection;

final class ClozePileReadyCounts
{
    public static function merge(int $userId, array $counts): array
    {
        $now = now();
        $cards = ClozeQueueSnapshot::load($userId)->eligible($now, ['new'])
            ->filter(fn (Card $card) => $card->new_queue_position !== null);
        foreach ($cards->groupBy('book_pile_id') as $pileId => $group) {
            // Collection grouping represents a null pile as the empty-string key.
            if ($pileId === '') {
                $counts['uncategorized']['ready_count'] += self::families($group);
            } else {
                $counts['piles'][$pileId] ??= ['new_count' => 0, 'ready_count' => 0, 'introduced_count' => 0];
                $counts['piles'][$pileId]['ready_count'] += self::families($group);
            }
        }
        foreach ($cards->whereNotNull('book_chapter_id')->groupBy('book_chapter_id') as $chapterId => $group) {
            $counts['chapters'][$chapterId] ??= ['new_count' => 0, 'ready_count' => 0, 'introduced_count' => 0];
            $counts['chapters'][$chapterId]['ready_count'] += self::families($group);
        }
        $counts['learn_soon']['ready_count'] += self::families($cards->filter(fn (Card $card) => ClozeLessonScope::learnSoon($card, $now)));

        return $counts;
    }

    private static function families(Collection $cards): int
    {
        return $cards->unique('cloze_pilot_target_id')->count();
    }
}
