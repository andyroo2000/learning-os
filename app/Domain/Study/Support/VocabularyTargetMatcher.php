<?php

namespace App\Domain\Study\Support;

use App\Domain\Study\Enums\LearningConceptKind;
use App\Domain\Study\Enums\LearningConceptMatchMethod;
use App\Support\Japanese\BracketFurigana;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class VocabularyTargetMatcher
{
    /**
     * Only explicit learning targets belong here. Sentence tokens remain context.
     *
     * @param  list<array{field: string, raw: string, normalized: string, tokens: list<array<string, string>>}>  $candidates
     * @return array<string, array{method: LearningConceptMatchMethod, confidence: float, evidence: array<string, mixed>}>
     */
    public function match(array $candidates, ?string $reading = null): array
    {
        $targets = [];
        foreach ($candidates as $candidate) {
            $targets[] = $this->forms($candidate, $reading);
        }

        $aliases = $this->aliases(array_merge(...$targets));
        $matches = [];
        foreach ($targets as $index => $forms) {
            foreach ($forms as $form) {
                $alias = $this->uniqueAlias($aliases, $form);
                if ($alias !== null) {
                    $matches[$alias->concept_id] ??= $this->matchDetails($candidates[$index], $form, $alias);
                    break;
                }
            }
        }

        return $matches;
    }

    /** @return list<array{word: string, reading: ?string, base: bool}> */
    private function forms(array $candidate, ?string $reading): array
    {
        $word = $candidate['normalized'];
        if (str_contains($candidate['raw'], '[')) {
            $reading = $candidate['raw'];
            $word = LearningConceptText::normalize(preg_replace('/\[[^]]+]/u', '', $reading));
        }

        $readings = VocabularyTargetReading::aligned($word, $reading);
        if ($readings !== null && count($readings) !== 1) {
            return [];
        }

        $kana = $readings[0] ?? $this->standaloneReading($word, $reading);
        $forms = [['word' => $word, 'reading' => $kana, 'base' => false]];
        $base = $this->dictionaryForm($word, $candidate['tokens']);
        if ($base !== null && $base !== $word) {
            $forms[] = [
                'word' => $base,
                'reading' => VocabularyTargetReading::aligned($word, $reading, $base)[0] ?? null,
                'base' => true,
            ];
        }

        return $forms;
    }

    private function standaloneReading(string $word, ?string $reading): ?string
    {
        if (! BracketFurigana::needsReading($word)) {
            return VocabularyTargetReading::hiragana($word);
        }

        return preg_match('/^[ぁ-ゖァ-ヺー]+$/u', $reading ?? '') === 1
            ? VocabularyTargetReading::hiragana($reading)
            : null;
    }

    /** @param  list<array<string, string>>  $tokens */
    private function dictionaryForm(string $word, array $tokens): ?string
    {
        if ($tokens === [] || implode('', array_column($tokens, 'surface')) !== $word) {
            return null;
        }

        $head = array_shift($tokens);
        foreach ($tokens as $token) {
            if (! $this->isInflection($token)) {
                return null;
            }
        }

        return VocabularyTargetReading::sameStem($head['surface'], $head['base']) ? $head['base'] : null;
    }

    private function isInflection(array $token): bool
    {
        return str_starts_with($token['partOfSpeech'] ?? '', '助動詞')
            || in_array($token['surface'], ['て', 'で'], true)
            || in_array($token['base'], ['する', '為る'], true);
    }

    private function aliases(array $forms): Collection
    {
        $keys = array_unique(array_filter([...array_column($forms, 'word'), ...array_column($forms, 'reading')]));
        if ($keys === []) {
            return collect();
        }

        return DB::table('learning_concept_aliases as aliases')
            ->join('learning_concepts as concepts', 'concepts.id', '=', 'aliases.concept_id')
            ->where('concepts.language', 'ja')
            ->where('concepts.kind', LearningConceptKind::Vocabulary->value)
            ->whereIn('concepts.jlpt_level', [1, 2, 3, 4, 5])
            ->whereIn('aliases.alias_kind', ['expression', 'reading'])
            ->whereIn('aliases.normalized_key', $keys)
            ->get(['aliases.*', 'concepts.normalized_key as expression', 'concepts.normalized_reading'])
            ->groupBy('normalized_key');
    }

    private function uniqueAlias(Collection $aliases, array $form): ?object
    {
        $word = $form['word'];
        $reading = $form['reading'];
        if (! BracketFurigana::needsReading($word)) {
            return $this->kanaAlias($aliases, $word, $reading);
        }

        $expressions = $aliases->get($word, collect())->whereStrict('alias_kind', 'expression');
        if ($expressions->isNotEmpty()) {
            $matches = $expressions->filter(fn ($alias) => $reading === null
                || VocabularyTargetReading::hiragana($alias->normalized_reading ?? '') === $reading);
        } else {
            $matches = $aliases->get($reading, collect())->whereStrict('alias_kind', 'reading')
                ->filter(fn ($alias) => $this->compatibleSpelling($word, $alias->expression));
        }

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function kanaAlias(Collection $aliases, string $word, ?string $reading): ?object
    {
        // Even an exact kana spelling may be a homophone of another concept.
        $matches = $aliases->get($word, collect())
            ->merge($aliases->get($reading, collect()))
            ->sortBy('alias_kind')
            ->unique('concept_id');
        if ($matches->count() !== 1) {
            return null;
        }

        $alias = $matches->first();

        return mb_strlen($word) >= 2 || $alias->alias_kind === 'expression' ? $alias : null;
    }

    private function compatibleSpelling(string $word, string $expression): bool
    {
        // Mixed spellings can omit kanji (紙へい → 紙幣) or add okurigana
        // (支払い → 支払), but every written kanji must still correspond.
        $kana = '/[ぁ-ゖァ-ヺー]+/u';
        $visible = preg_replace($kana, '', $word);

        return $visible !== $word && str_contains(preg_replace($kana, '', $expression), $visible);
    }

    private function matchDetails(array $candidate, array $form, object $alias): array
    {
        $exact = ! $form['base'] && $alias->alias_kind === 'expression';

        return [
            'method' => $form['base'] ? LearningConceptMatchMethod::Token : LearningConceptMatchMethod::Exact,
            'confidence' => $exact ? 1.0 : 0.9,
            'evidence' => array_filter([
                'role' => 'tested',
                'field' => $candidate['field'],
                'matchedText' => $candidate['raw'],
                'aliasKind' => $alias->alias_kind,
                'reading' => $form['reading'],
                'token' => $form['base'] ? $form['word'] : null,
                'tokenForm' => $form['base'] ? 'base' : null,
            ]),
        ];
    }
}
