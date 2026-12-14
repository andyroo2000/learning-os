<?php

namespace Tests\Unit\Study;

use App\Domain\Study\Enums\LearningConceptMatchMethod;
use App\Domain\Study\Support\LearningConceptText;
use App\Domain\Study\Support\VocabularyTargetMatcher;
use App\Domain\Study\Support\VocabularyTargetReading;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VocabularyTargetMatcherTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('targets')]
    public function test_only_an_unambiguous_target_receives_credit(string $word, ?string $reading, ?string $concept): void
    {
        $matches = app(VocabularyTargetMatcher::class)->match([$this->candidate($word)], $reading);

        $this->assertSame($concept === null ? [] : [$concept], array_keys($matches));
    }

    public static function targets(): iterable
    {
        yield 'floor' => ['床', 'リビングの床[ゆか]に座[すわ]る。', 'n3-vocab-1349380-0698174a'];
        yield 'bed' => ['床', '床[とこ]に入[はい]る。', 'n1-vocab-1349370-cc6e4326'];
        yield 'inline' => ['床[ゆか]', null, 'n3-vocab-1349380-0698174a'];
        yield 'bare reading' => ['床', 'ユカ', 'n3-vocab-1349380-0698174a'];
        yield 'no reading' => ['床', null, null];
        yield 'different word carries the reading' => ['床', '床と由香[ゆか]', null];
        yield 'two conflicting occurrences' => ['床', '床[とこ]と床[ゆか]', null];
        yield 'wrong reading on a unique spelling' => ['元', '十[じゅう]元[げん]', null];
        yield 'part of a grouped reading' => ['元', '十元[じゅうげん]です。', null];
        yield 'whole compound unrelated to origin' => ['十元', '十元[じゅうげん]', null];
        yield 'unrelated same reading' => ['校歌', '校歌[こうか]', null];
        yield 'coin only' => ['硬貨', '硬貨[こうか]', 'n3-vocab-1280530-622b6b39'];
        yield 'ambiguous kana' => ['あつい', null, null];
        yield 'kana spelling collides with another reading' => ['たびたび', null, null];
        yield 'unique kana' => ['しんぶん', null, 'n5-vocab-1362360-b8317395'];
        yield 'mixed spelling' => ['紙へい', '紙[し]へいを使[つか]う。', 'n2-vocab-1311600-fbbaa47b'];
        yield 'additional okurigana' => ['支払い', '支払[しはら]い', 'n3-vocab-1594480-05487c16'];
        yield 'split annotations' => ['追い付く', '追[お]い付[つ]く', 'n3-vocab-1588810-c30ba80a'];
    }

    public function test_matching_uses_one_scoped_query_and_records_tested_evidence(): void
    {
        $candidates = [$this->candidate('硬貨'), $this->candidate('床')];
        $this->expectsDatabaseQueryCount(1);
        $matches = app(VocabularyTargetMatcher::class)->match($candidates, '床[ゆか]に硬貨[こうか]がある。');

        $this->assertCount(2, $matches);
        $floor = $matches['n3-vocab-1349380-0698174a'];
        $this->assertSame(LearningConceptMatchMethod::Exact, $floor['method']);
        $this->assertSame('tested', $floor['evidence']['role']);
        $this->assertSame('prompt.clozeAnswerText', $floor['evidence']['field']);
        $this->assertSame('ゆか', $floor['evidence']['reading']);
    }

    public function test_a_kana_expression_does_not_require_a_redundant_reading(): void
    {
        $id = 'n5-vocab-1076190-2d5a93eb';
        DB::table('learning_concepts')->where('id', $id)->update(['normalized_reading' => null]);
        DB::table('learning_concept_aliases')->where('concept_id', $id)->where('alias_kind', 'reading')->delete();

        $matches = app(VocabularyTargetMatcher::class)->match([$this->candidate('タクシー')]);

        $this->assertSame([$id], array_keys($matches));
    }

    public function test_inflection_preserves_the_annotated_stem_and_excludes_context(): void
    {
        $target = $this->candidate('注いだ', [
            ['surface' => '注い', 'base' => '注ぐ', 'partOfSpeech' => '動詞-一般'],
            ['surface' => 'だ', 'base' => 'た', 'partOfSpeech' => '助動詞'],
        ]);
        $matches = app(VocabularyTargetMatcher::class)->match([$target], '水[みず]を注[そそ]いだ。');

        $this->assertSame(['n3-vocab-1581730-bcf9e88b'], array_keys($matches));
        $match = reset($matches);
        $this->assertSame(LearningConceptMatchMethod::Token, $match['method']);
        $this->assertSame('注ぐ', $match['evidence']['token']);
        $this->assertSame('そそぐ', $match['evidence']['reading']);
    }

    public function test_a_single_constituent_or_ambiguous_tokenizer_spelling_cannot_be_a_target(): void
    {
        $targets = [
            $this->candidate('十元', [['surface' => '十', 'base' => '十'], ['surface' => '元', 'base' => '元']]),
            $this->candidate('帰った', [
                ['surface' => '帰っ', 'base' => '返る'],
                ['surface' => 'た', 'base' => 'た', 'partOfSpeech' => '助動詞'],
            ]),
            $this->candidate('あつい', [['surface' => 'あつい', 'base' => '暑い']]),
        ];

        $this->assertSame([], app(VocabularyTargetMatcher::class)->match($targets));
    }

    public function test_context_filter_uses_whole_annotations_and_rejects_conflicting_readings(): void
    {
        $this->assertFalse(VocabularyTargetReading::allows('元', '十元[じゅうげん]', 'もと'));
        $this->assertFalse(VocabularyTargetReading::allows('元', '十[じゅう]元[げん]', 'もと'));
        $this->assertTrue(VocabularyTargetReading::allows('元', '元[もと]の値段[ねだん]', 'もと'));
        $this->assertTrue(VocabularyTargetReading::allows('床', null, 'ゆか'));
        $this->assertFalse(VocabularyTargetReading::allows('帰っ', '帰[かえ]った', 'かえる', '返る'));
        $this->assertFalse(VocabularyTargetReading::allows('あつい', null, 'あつい', '暑い'));
        $this->assertTrue(VocabularyTargetReading::allows('注い', '注[つ]いだ', 'つぐ', '注ぐ'));
        $this->assertFalse(VocabularyTargetReading::allows('注い', '注[つ]いだ', 'そそぐ', '注ぐ'));
    }

    private function candidate(string $raw, array $tokens = []): array
    {
        return [
            'raw' => $raw,
            'normalized' => LearningConceptText::normalize($raw),
            'field' => 'prompt.clozeAnswerText',
            'tokens' => $tokens,
        ];
    }
}
