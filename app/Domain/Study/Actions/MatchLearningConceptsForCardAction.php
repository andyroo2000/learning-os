<?php

namespace App\Domain\Study\Actions;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Japanese\Contracts\JapaneseTokenizer;
use App\Domain\Japanese\Exceptions\JapaneseTokenizationException;
use App\Domain\Study\Enums\LearningConceptMatchMethod;
use App\Domain\Study\Enums\LearningConceptMatchSource;
use App\Domain\Study\Results\LearningConceptMatchResult;
use App\Domain\Study\Support\GrammarCardMatcher;
use App\Domain\Study\Support\LearningConceptText;
use App\Domain\Study\Support\VocabularyCardMatcher;
use Illuminate\Support\Facades\DB;

final class MatchLearningConceptsForCardAction
{
    public const CLASSIFIER_VERSION = 'jlpt-n1-n5-rules-v7';

    public function __construct(
        private readonly JapaneseTokenizer $tokenizer,
        private readonly VocabularyCardMatcher $vocabulary,
        private readonly GrammarCardMatcher $grammar,
    ) {}

    public function handle(Card $card, LearningConceptMatchSource $source, bool $persist = true): LearningConceptMatchResult
    {
        $matches = $this->matches($card, $source);

        if (! $persist) {
            return new LearningConceptMatchResult(count($matches), 0);
        }

        $persistedCount = DB::transaction(
            fn (): int => $this->persistMatches($card, $matches, $source),
        );

        return new LearningConceptMatchResult(count($matches), $persistedCount);
    }

    /** @return array<string, array{method: LearningConceptMatchMethod, confidence: float, evidence: array<string, mixed>}> */
    private function matches(Card $card, LearningConceptMatchSource $source): array
    {
        $tokenizedCandidates = $this->tokenizedCandidates($card);
        $this->assertTokenizationSucceeded($source);

        return $this->vocabulary->match($card, $tokenizedCandidates) + $this->grammar->match($tokenizedCandidates);
    }

    private function assertTokenizationSucceeded(LearningConceptMatchSource $source): void
    {
        if ($source === LearningConceptMatchSource::Backfill && $this->tokenizer->hadFailure()) {
            throw new JapaneseTokenizationException('Japanese tokenization failed during concept backfill.');
        }
    }

    /**
     * @param  array<string, array{method: LearningConceptMatchMethod, confidence: float, evidence: array<string, mixed>}>  $matches
     */
    private function persistMatches(
        Card $card,
        array $matches,
        LearningConceptMatchSource $source,
    ): int {
        $manualConceptIds = DB::table('card_learning_concepts')
            ->where('card_id', $card->getKey())
            ->where('match_source', LearningConceptMatchSource::Manual->value)
            ->pluck('concept_id')
            ->all();

        DB::table('card_learning_concepts')
            ->where('card_id', $card->getKey())
            ->where('match_source', '!=', LearningConceptMatchSource::Manual->value)
            ->delete();

        $protected = $this->protectedConcepts($manualConceptIds, array_keys($matches));
        $rows = $this->matchRows($card, $matches, $protected, $source);

        if ($rows !== []) {
            DB::table('card_learning_concepts')->insert($rows);
        }

        return count($rows);
    }

    /**
     * The catalog sometimes lists alternate spellings of the same dictionary
     * entry at different levels. Never add a second link over a reviewed choice.
     *
     * @param  list<string>  $manual
     * @param  list<string>  $candidates
     * @return list<string>
     */
    private function protectedConcepts(array $manual, array $candidates): array
    {
        if ($manual === [] || $candidates === []) {
            return $manual;
        }

        $equivalent = DB::table('learning_concepts as reviewed')
            ->join('learning_concepts as candidate', function ($join): void {
                $join->on('candidate.language', '=', 'reviewed.language')
                    ->on('candidate.kind', '=', 'reviewed.kind')
                    ->on('candidate.source_name', '=', 'reviewed.source_name')
                    ->on('candidate.source_id', '=', 'reviewed.source_id')
                    ->on('candidate.normalized_reading', '=', 'reviewed.normalized_reading');
            })
            ->where('reviewed.kind', 'vocabulary')
            ->whereIn('reviewed.id', $manual)
            ->whereIn('candidate.id', $candidates)
            ->pluck('candidate.id');

        return [...$manual, ...$equivalent];
    }

    /**
     * @param  array<string, array{method: LearningConceptMatchMethod, confidence: float, evidence: array<string, mixed>}>  $matches
     * @param  list<string>  $manualConceptIds
     * @return list<array<string, mixed>>
     */
    private function matchRows(
        Card $card,
        array $matches,
        array $manualConceptIds,
        LearningConceptMatchSource $source,
    ): array {
        $now = now();
        $rows = [];

        foreach (array_diff_key($matches, array_flip($manualConceptIds)) as $conceptId => $match) {
            $rows[] = [
                'card_id' => $card->getKey(),
                'concept_id' => $conceptId,
                'match_method' => $match['method']->value,
                'match_source' => $source->value,
                'confidence' => $match['confidence'],
                'classifier_version' => self::CLASSIFIER_VERSION,
                'evidence' => json_encode($match['evidence'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function candidateValues(Card $card): array
    {
        return [
            'frontText' => $card->front_text,
            'backText' => $card->back_text,
            ...$this->stringValues('prompt.', $card->prompt_json ?? []),
            ...$this->stringValues('answer.', $card->answer_json ?? []),
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, string>
     */
    private function stringValues(string $prefix, array $values): array
    {
        $strings = [];

        foreach ($values as $key => $value) {
            if (is_string($value)) {
                $strings[$prefix.$key] = $value;
            }
        }

        return $strings;
    }

    /** @return list<array{field: string, raw: string, normalized: string, tokens: list<array<string, string>>}> */
    private function tokenizedCandidates(Card $card): array
    {
        $tokenizable = [];
        foreach ($this->candidateValues($card) as $field => $raw) {
            if ($this->isReadingField($field) || ! $this->isJapaneseText($raw)) {
                continue;
            }

            // Preserve inline readings for disambiguation, never tokenize the annotations.
            $tokenizationText = preg_replace('/\[[^\]]+]/u', '', $raw) ?? $raw;
            $normalized = LearningConceptText::normalize($tokenizationText);
            $tokenizable[] = compact('field', 'raw', 'tokenizationText', 'normalized');
        }

        $tokenGroups = $this->tokenizer->tokenize(array_column($tokenizable, 'tokenizationText'));

        foreach ($tokenizable as $index => $candidate) {
            $tokenizable[$index]['tokens'] = $tokenGroups[$index] ?? [];
            unset($tokenizable[$index]['tokenizationText']);
        }

        return $tokenizable;
    }

    private function isJapaneseText(mixed $raw): bool
    {
        return is_string($raw) && LearningConceptText::containsJapanese($raw);
    }

    private function isReadingField(string $field): bool
    {
        $field = strtolower($field);

        return str_contains($field, 'reading') || str_contains($field, 'kana');
    }
}
