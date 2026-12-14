<?php

namespace App\Domain\Study\Actions;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Study\Enums\LearningConceptKind;
use App\Domain\Study\Enums\LearningConceptReviewStatus;
use App\Domain\Study\Enums\StudyMasteryLevel;
use App\Domain\Study\MasteryStabilitySql;
use App\Domain\Study\VocabularyCoverageSql;
use App\Domain\Vocabulary\Enums\VocabVariantStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class GetJlptMasteryAction
{
    /**
     * @return array<'N5'|'N4'|'N3'|'N2'|'N1', array<'vocabulary'|'grammar', array{mastery_percent: int, known: int, known_from_cards: int, known_from_wanikani: int, known_from_both: int, matched: int, tested?: int, context_only?: int, covered: int, total: int}>>
     */
    public function handle(int $userId, ?string $courseId = null, ?string $deckId = null): array
    {
        $bestCard = $this->bestCardPerConcept($userId, $courseId, $deckId);
        $includeWaniKani = $courseId === null && $deckId === null;
        $wanikaniKnown = DB::table('user_wanikani_assignments as assignments')
            ->join(
                'wanikani_subject_learning_concepts as links',
                'links.subject_id',
                '=',
                'assignments.subject_id',
            )
            ->where('assignments.user_id', $userId)
            ->whereNotNull('assignments.passed_at')
            ->distinct()
            ->select('links.concept_id');

        $wanikaniKnownPredicate = $includeWaniKani
            ? 'wanikani_known.concept_id IS NOT NULL'
            : '0 = 1';
        $rows = DB::table('learning_concepts as concepts')
            ->leftJoinSub($bestCard, 'best_card', 'best_card.concept_id', '=', 'concepts.id')
            // Scoped calls describe only the selected card set, so they skip the
            // user-wide WaniKani join instead of executing a neutralized subquery.
            ->when(
                $includeWaniKani,
                fn ($query) => $query->leftJoinSub(
                    $wanikaniKnown,
                    'wanikani_known',
                    'wanikani_known.concept_id',
                    '=',
                    'concepts.id',
                ),
            )
            ->where('concepts.language', 'ja')
            ->whereIn('concepts.jlpt_level', [1, 2, 3, 4, 5])
            ->whereIn('concepts.review_status', [
                LearningConceptReviewStatus::Seed->value,
                LearningConceptReviewStatus::Draft->value,
            ])
            ->groupBy('concepts.jlpt_level', 'concepts.kind')
            ->select('concepts.jlpt_level', 'concepts.kind')
            ->selectRaw('COUNT(concepts.id) AS total')
            ->selectRaw('COALESCE(SUM(best_card.tested), 0) AS tested')
            ->selectRaw('COALESCE(SUM(CASE WHEN best_card.concept_id IS NULL THEN 0 ELSE 1 END), 0) AS covered')
            ->selectRaw("COALESCE(SUM(CASE WHEN best_card.known_weight = 1 OR {$wanikaniKnownPredicate} THEN 1 ELSE 0 END), 0) AS known_count")
            ->selectRaw('COALESCE(SUM(CASE WHEN best_card.known_weight = 1 THEN 1 ELSE 0 END), 0) AS known_from_cards')
            ->selectRaw("COALESCE(SUM(CASE WHEN {$wanikaniKnownPredicate} THEN 1 ELSE 0 END), 0) AS known_from_wanikani")
            ->selectRaw("COALESCE(SUM(CASE WHEN best_card.known_weight = 1 AND {$wanikaniKnownPredicate} THEN 1 ELSE 0 END), 0) AS known_from_both")
            ->get()
            ->keyBy(fn (object $row): string => (string) $row->jlpt_level.'-'.$row->kind);

        return $this->levelMetrics($rows);
    }

    private function bestCardPerConcept(int $userId, ?string $courseId, ?string $deckId): Builder
    {
        $stability = MasteryStabilitySql::expression();
        $cardLinks = DB::table('card_learning_concepts as links')
            ->join('learning_concepts as linked', 'linked.id', '=', 'links.concept_id')
            ->join('cards', 'cards.id', '=', 'links.card_id')
            ->join('decks', 'decks.id', '=', 'cards.deck_id')
            ->where('decks.user_id', $userId)
            ->whereNull('cards.deleted_at')
            ->whereNull('decks.deleted_at')
            ->where(function ($query): void {
                $query
                    ->whereNull('cards.variant_status')
                    ->orWhere('cards.variant_status', VocabVariantStatus::Available->value);
            })
            ->when($courseId !== null, fn ($query) => $query->where('decks.course_id', $courseId))
            ->when($deckId !== null, fn ($query) => $query->where('cards.deck_id', $deckId))
            ->select('links.concept_id')
            ->selectRaw(VocabularyCoverageSql::weight().' AS target_weight')
            ->selectRaw("CASE WHEN cards.study_status = ? AND {$stability} >= ? THEN 1 ELSE 0 END AS guru",
                [CardStudyStatus::Review->value, StudyMasteryLevel::GURU_STABILITY_DAYS]);

        // A new target and a separate Guru sentence must never combine into mastery.
        return DB::query()->fromSub($cardLinks, 'card_links')
            ->whereNotNull('target_weight')
            ->groupBy('concept_id')
            ->select('concept_id')
            ->selectRaw('MAX(target_weight) AS tested')
            ->selectRaw('MAX(target_weight * guru) AS known_weight');
    }

    /** @return array<'N5'|'N4'|'N3'|'N2'|'N1', array<'vocabulary'|'grammar', array{mastery_percent: int, known: int, known_from_cards: int, known_from_wanikani: int, known_from_both: int, matched: int, tested?: int, context_only?: int, covered: int, total: int}>> */
    private function levelMetrics(Collection $rows): array
    {
        $result = [];
        foreach ([5, 4, 3, 2, 1] as $level) {
            $result['N'.$level] = [
                'vocabulary' => $this->metric($rows->get($level.'-'.LearningConceptKind::Vocabulary->value), vocabulary: true),
                'grammar' => $this->metric($rows->get($level.'-'.LearningConceptKind::Grammar->value)),
            ];
        }

        return $result;
    }

    /**
     * @return array{mastery_percent: int, known: int, known_from_cards: int, known_from_wanikani: int, known_from_both: int, matched: int, tested?: int, context_only?: int, covered: int, total: int}
     */
    private function metric(?object $row, bool $vocabulary = false): array
    {
        $total = (int) ($row?->total ?? 0);
        $known = (int) ($row?->known_count ?? 0);
        $matched = (int) ($row?->covered ?? 0);

        $tested = (int) ($row?->tested ?? 0);

        return [
            'mastery_percent' => $total === 0 ? 0 : (int) round(($known / $total) * 100),
            'known' => $known,
            'known_from_cards' => (int) ($row?->known_from_cards ?? 0),
            'known_from_wanikani' => (int) ($row?->known_from_wanikani ?? 0),
            'known_from_both' => (int) ($row?->known_from_both ?? 0),
            'matched' => $matched,
            // Retain the original key for older clients while they migrate to matched.
            'covered' => $matched,
            'total' => $total,
            ...($vocabulary ? ['tested' => $tested, 'context_only' => $matched - $tested] : []),
        ];
    }
}
