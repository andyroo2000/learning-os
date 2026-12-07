<?php

namespace App\Domain\Study\Services;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\ClozeQueue\ClozePileReadyCounts;
use App\Domain\Study\Support\StudyPileQueue;
use Illuminate\Database\Eloquent\Builder;

final class StudyPileCounts
{
    private const EMPTY_COUNTS = ['new_count' => 0, 'ready_count' => 0, 'introduced_count' => 0];

    public function forUser(int $userId, bool $rotating = false): array
    {
        $rows = $this->aggregate(Card::query()->ownedByActiveDeck($userId))
            ->addSelect('cards.book_pile_id', 'cards.book_chapter_id')
            ->groupBy('cards.book_pile_id', 'cards.book_chapter_id')->get();
        $result = ['piles' => [], 'chapters' => [], 'uncategorized' => self::EMPTY_COUNTS];
        foreach ($rows as $row) {
            $counts = $this->counts($row);
            if ($row->book_pile_id === null) {
                $result['uncategorized'] = $counts;

                continue;
            }
            $existing = $result['piles'][$row->book_pile_id] ?? self::EMPTY_COUNTS;
            foreach ($counts as $key => $count) {
                $existing[$key] += $count;
            }
            $result['piles'][$row->book_pile_id] = $existing;
            if ($row->book_chapter_id !== null) {
                $result['chapters'][$row->book_chapter_id] = $counts;
            }
        }
        $soon = Card::query()->ownedByActiveDeck($userId);
        StudyPileQueue::learnSoon($soon, now());
        $result['learn_soon'] = $this->counts($this->aggregate($soon)->first());

        return $rotating ? ClozePileReadyCounts::merge($userId, $result) : $result;
    }

    public function decorate(array $pile, array $counts): array
    {
        $pile = [...$pile, ...($counts['piles'][$pile['id']] ?? self::EMPTY_COUNTS)];
        $pile['chapters'] = array_map(fn ($chapter) => [
            ...$chapter, ...($counts['chapters'][$chapter['id']] ?? self::EMPTY_COUNTS),
        ], $pile['chapters']);

        return $pile;
    }

    private function aggregate(Builder $query): Builder
    {
        $activeSource = StudyPileQueue::eligibilitySql();

        // Legacy imports can already be learned without an introduction timestamp.
        // Suspended/buried alone is not learning evidence; untouched cards can be parked.
        return $query->select([])->selectRaw(<<<SQL
            SUM(CASE WHEN cards.study_status = 'new' THEN 1 ELSE 0 END) AS new_count,
            SUM(CASE WHEN cards.study_status = 'new'
                AND cards.cloze_pilot_target_id IS NULL
                AND (cards.variant_status IS NULL OR cards.variant_status = 'available')
                AND cards.new_queue_position IS NOT NULL
                AND (cards.introduction_available_at IS NULL OR cards.introduction_available_at <= ?)
                AND {$activeSource} THEN 1 ELSE 0 END) AS ready_count,
            SUM(CASE WHEN cards.introduced_at IS NOT NULL
                OR cards.study_status IN ('learning', 'review', 'relearning')
                OR (cards.study_status IN ('suspended', 'buried')
                    AND (cards.last_reviewed_at IS NOT NULL OR cards.source_reps > 0))
                THEN 1 ELSE 0 END) AS introduced_count
            SQL, [now()]);
    }

    private function counts(?object $row): array
    {
        return [
            'new_count' => (int) ($row?->new_count ?? 0),
            'ready_count' => (int) ($row?->ready_count ?? 0),
            'introduced_count' => (int) ($row?->introduced_count ?? 0),
        ];
    }
}
