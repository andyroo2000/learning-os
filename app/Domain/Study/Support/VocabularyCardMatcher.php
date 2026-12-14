<?php

namespace App\Domain\Study\Support;

use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\Enums\LearningConceptKind;
use App\Domain\Study\Enums\LearningConceptMatchMethod;
use Illuminate\Support\Facades\DB;

final class VocabularyCardMatcher
{
    public function __construct(private readonly VocabularyTargetMatcher $targets) {}

    /**
     * Reuse the grammar tokenizer batch, but only inspect the actual study text.
     * Notes, hints, synthesized audio overrides and standalone readings are not examples.
     *
     * @param  list<array{field: string, raw: string, normalized: string, tokens: list<array<string, string>>}>  $candidates
     * @return array<string, array{method: LearningConceptMatchMethod, confidence: float, evidence: array<string, mixed>}>
     */
    public function match(Card $card, array $candidates): array
    {
        $fields = array_column($candidates, null, 'field');
        $cloze = $card->card_type === CardType::Cloze || isset($card->prompt_json['clozeAnswerText']);
        $primary = $this->primaryText($fields, $cloze, $card->card_type === CardType::Production);
        $target = $cloze ? $this->first($fields, ['prompt.clozeAnswerText']) : $primary;
        $reading = $this->reading($card, $cloze, $primary['raw'] ?? '');
        $tested = $target === null ? [] : $this->targets->match([$target], $reading);

        $examples = [$primary, $fields['answer.sentenceJp'] ?? null];
        $tokens = $this->tokens(array_filter($examples));
        $context = $this->context($tokens, $reading);

        // The same word may also occur elsewhere on this card.
        return $tested + $context;
    }

    private function primaryText(array $fields, bool $cloze, bool $production): ?array
    {
        if ($cloze) {
            return $this->first($fields, ['answer.restoredText', 'answer.expression', 'backText', 'prompt.clozeDisplayText', 'frontText']);
        }

        $fallback = $production ? ['backText', 'frontText'] : ['frontText', 'backText'];

        return $this->first($fields, ['answer.expression', 'answer.text', 'prompt.cueText', 'prompt.text', ...$fallback]);
    }

    private function first(array $fields, array $keys): ?array
    {
        foreach ($keys as $key) {
            $candidate = $fields[$key] ?? null;
            if ($candidate !== null) {
                return $candidate;
            }
        }

        return null;
    }

    private function reading(Card $card, bool $cloze, string $text): ?string
    {
        if (str_contains($text, '[') && ! str_contains($text, '[...]')) {
            return $text;
        }

        $answer = $card->answer_json ?? [];
        $reading = $answer['restoredTextReading'] ?? $answer['expressionReading'] ?? $card->prompt_json['cueReading'] ?? null;
        if (! is_string($reading)) {
            return null;
        }

        return $cloze && ! str_contains($reading, '[') ? null : $reading;
    }

    private function tokens(array $examples): array
    {
        $tokens = [];
        foreach ($examples as $example) {
            foreach ($example['tokens'] as $token) {
                $this->appendForms($tokens, $example, $token);
            }
        }

        return $tokens;
    }

    private function appendForms(array &$tokens, array $example, array $token): void
    {
        // A conjugated stem can itself be a different word, such as あっ
        // (an exclamation) inside あった (there was).
        $inflected = $token['surface'] !== $token['base']
            && preg_match('/^(動詞|形容詞|助動詞)/u', $token['partOfSpeech'] ?? '') === 1;
        $forms = $inflected ? ['base'] : ['surface', 'base'];
        foreach ($forms as $form) {
            $key = LearningConceptText::normalize($token[$form]);
            if ($key !== '') {
                $tokens[$key] ??= [
                    'field' => $example['field'],
                    'matchedText' => $example['raw'],
                    'surface' => $token['surface'],
                    'token' => $token[$form],
                    'tokenForm' => $form,
                    'role' => 'context',
                ];
            }
        }
    }

    private function context(array $tokens, ?string $reading): array
    {
        if ($tokens === []) {
            return [];
        }

        $aliases = DB::table('learning_concept_aliases as aliases')
            ->join('learning_concepts as concepts', 'concepts.id', '=', 'aliases.concept_id')
            ->where('concepts.language', 'ja')
            ->whereIn('concepts.jlpt_level', [1, 2, 3, 4, 5])
            ->where('concepts.kind', LearningConceptKind::Vocabulary->value)
            ->whereIn('aliases.alias_kind', ['expression', 'reading'])
            ->whereIn('aliases.normalized_key', array_keys($tokens))
            ->get(['aliases.concept_id', 'aliases.alias_kind', 'aliases.normalized_key', 'concepts.normalized_reading'])
            ->groupBy('normalized_key')
            ->filter(fn ($group): bool => $group->unique('concept_id')->count() === 1);

        $matches = [];
        foreach ($aliases as $key => $group) {
            $alias = $group->firstWhere('alias_kind', 'expression');
            $evidence = $tokens[$key];
            $annotation = $evidence['field'] === 'answer.sentenceJp' ? $evidence['matchedText'] : $reading;
            if ($alias !== null && VocabularyTargetReading::allows(
                $evidence['surface'], $annotation, $alias->normalized_reading, $evidence['token'],
            )) {
                $matches[$alias->concept_id] = [
                    'method' => LearningConceptMatchMethod::Token,
                    'confidence' => 0.9,
                    'evidence' => $evidence,
                ];
            }
        }

        return $matches;
    }
}
