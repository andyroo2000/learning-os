<?php

namespace App\Domain\Study\Support;

use App\Domain\Study\Enums\LearningConceptMatchMethod;

final class GrammarCardMatcher
{
    public function __construct(
        private readonly N5GrammarRuleMatcher $n5,
        private readonly N4GrammarRuleMatcher $n4,
        private readonly AdvancedGrammarRuleMatcher $advanced,
    ) {}

    /**
     * @param  list<array{field: string, raw: string, normalized: string, tokens: list<array<string, string>>}>  $candidates
     * @return array<string, array{method: LearningConceptMatchMethod, confidence: float, evidence: array<string, mixed>}>
     */
    public function match(array $candidates): array
    {
        $matches = [];
        foreach ([$this->n5, $this->n4, $this->advanced] as $matcher) {
            foreach ($matcher->match($candidates) as $conceptId => $evidence) {
                $matches[$conceptId] = [
                    'method' => LearningConceptMatchMethod::Classifier,
                    'confidence' => 0.85,
                    'evidence' => $evidence,
                ];
            }
        }

        return $matches;
    }
}
