<?php

namespace Tests\Unit\Domain\Study;

use App\Domain\Study\Results\DailyAudioAmbienceBoundary;
use App\Domain\Study\Results\DailyAudioLearningAtom;
use App\Domain\Study\Results\DailyAudioScriptUnit;
use App\Domain\Study\Services\DailyAudioDrillScriptGenerator;
use App\Domain\Study\Services\OpenAiStudyCardGenerator;
use App\Support\Audio\AudioCue;
use App\Support\Audio\AudioCueUnit;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DailyAudioDrillScriptGeneratorTest extends TestCase
{
    public function test_it_builds_balanced_recognition_and_production_drills_from_safe_enhancements(): void
    {
        $generator = $this->generatorReturning($this->balancedEnhancementResponse(), function (
            string $system,
            string $prompt,
            ?string $model,
            ?string $reasoningEffort,
        ): bool {
            $this->assertStringContainsString('English fields must contain English only', $system);
            $this->assertStringContainsString('balanced ladder', $prompt);
            $this->assertStringContainsString('"cardId": "card-1"', $prompt);
            $this->assertSame('gpt-daily-test', $model);
            $this->assertSame('low', $reasoningEffort);

            return true;
        });

        config()->set([
            'services.openai.daily_audio_model' => 'gpt-daily-test',
            'services.openai.daily_audio_reasoning_effort' => 'low',
        ]);

        $result = $generator->generate(
            [$this->atom(['english' => '物の値段'])],
            'fishaudio:english',
            'ja-JP-Wavenet-C',
        );
        $script = $result->scriptUnits();
        $l2Units = collect($script)->where('type', 'L2');

        $this->assertSame([1.0], $l2Units->pluck('speed')->unique()->values()->all());
        $this->assertTrue($l2Units->contains('text', 'この町は物価が高いです。'));
        $this->assertTrue($l2Units->contains('text', '大阪は物価が安いです。'));
        $this->assertTrue($l2Units->contains('text', '京都は家賃が高いです。'));
        $this->assertTrue($l2Units->contains('text', '物価が高くなりました。'));
        $this->assertTrue($l2Units->contains('text', '物価は高くありません。'));
        $this->assertFalse($l2Units->contains('text', '東京は物価が高いです。'));
        $this->assertFalse($l2Units->contains('text', '物価が下がりませんでした。'));
        $this->assertStringNotContainsString(
            'Tokyo wa',
            json_encode($script, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        );
        $this->assertSame([
            'enhancedAtomCount' => 1,
            'generatedPromptCount' => 5,
            'fallbackPromptCount' => 0,
            'missingCueCount' => 0,
            'totalPromptCount' => 5,
            'unitCount' => 217,
            'l2UnitCount' => 30,
            'l2UnitsWithReadingCount' => 30,
            'l2UnitsMissingReadingCount' => 0,
            'targetDurationMinutes' => 30,
            'availablePromptCount' => 5,
            'estimatedDurationSeconds' => 470,
            'durationContentExhausted' => true,
        ], $result->metadata);
    }

    #[DataProvider('recognitionResponses')]
    public function test_recognition_repeats_japanese_after_the_english_answer(array $response): void
    {
        $result = $this->generatorReturning($response)->generate(
            [$this->atom()],
            'fishaudio:english',
            'ja-JP-Wavenet-C',
        );
        $spoken = collect($result->scriptUnits())
            ->skipUntil(fn (array $unit): bool => $unit['type'] === 'marker'
                && str_starts_with($unit['label'], 'Recognition: '))
            ->whereIn('type', ['L2', 'narration_L1'])
            ->values();

        $this->assertSame(['L2', 'L2', 'narration_L1', 'L2', 'L2'], $spoken->take(5)->pluck('type')->all());
        $japanese = $spoken->first();
        $this->assertSame($japanese['text'], $spoken[1]['text']);
        $this->assertSame($japanese['text'], $spoken[3]['text']);
        $this->assertSame($japanese['text'], $spoken[4]['text']);
        $this->assertSame($japanese['reading'], $spoken[4]['reading']);
        $this->assertSame($japanese['translation'], $spoken[4]['translation']);
        $this->assertSame(1.0, $spoken[4]['speed']);
        $this->assertSame($japanese['reading'], $spoken[3]['reading']);
        $this->assertSame($japanese['translation'], $spoken[2]['text']);
        $this->assertSame($japanese['translation'], $spoken[3]['translation']);
        $this->assertSame(1.0, $spoken[3]['speed']);
        $this->assertSame('fishaudio:english', $spoken[2]['voiceId']);
        // The production section still asks in English before two Japanese readings.
        $this->assertSame('How do you say "'.$spoken[2]['text'].'"?', $spoken[6]['text']);
        $this->assertSame(['narration_L1', 'L2', 'L2'], $spoken->slice(6, 3)->pluck('type')->all());
    }

    #[DataProvider('recognitionResponses')]
    public function test_bells_and_clocks_bracket_sections_and_items(array $response): void
    {
        $result = $this->generatorReturning($response)->generate(
            [$this->atom()], 'fishaudio:english', 'ja-JP-Wavenet-C',
        );
        $sequence = collect($result->scriptUnits())
            ->reject(fn (array $unit): bool => $unit['type'] === 'marker')
            ->map(fn (array $unit): string => $unit['type'] === 'pause'
                ? 'pause:'.($unit['label'] ?? $unit['seconds'])
                : $unit['type'])
            ->values()->all();

        $this->assertSame([
            'narration_L1', 'pause:1', 'pause:single-bell', 'pause:1',
            'pause:1.65', 'L2', 'pause:8', 'pause:four-ticks', 'L2', 'pause:3', 'pause:1',
            'narration_L1', 'pause:0.35', 'pause:1.65', 'pause:four-ticks', 'L2', 'pause:0.55',
            'pause:four-ticks', 'L2', 'pause:0.35', 'pause:3', 'pause:two-tone-chime', 'pause:2',
            'narration_L1', 'pause:1', 'pause:single-bell', 'pause:1',
            'narration_L1', 'pause:0.35', 'pause:single-bell', 'pause:0.25',
            'pause:8', 'pause:four-ticks', 'L2', 'pause:0.55', 'pause:four-ticks', 'L2',
            'pause:0.35', 'pause:3', 'pause:two-tone-chime', 'pause:2', 'narration_L1',
        ], $sequence);
    }

    public function test_b_timing_uses_twelve_second_windows_for_words_and_sentences(): void
    {
        foreach (['prices', 'The living costs in this town have become much higher recently.'] as $english) {
            $result = $this->generatorReturning(['items' => []])->generate(
                [$this->atom(['english' => $english])], 'fishaudio:english', 'ja-JP-Wavenet-C',
            );
            $script = collect($result->scriptUnits());
            $this->assertCount(2, $script->where('seconds', 8));
            $this->assertCount(5, $script->where('label', 'four-ticks'));
            $this->assertCount(0, $script->filter(fn (array $u): bool => str_starts_with($u['label'] ?? '', 'thinking-clock')));
        }
    }

    public function test_background_lead_ins_and_chime_gaps_keep_english_clear(): void
    {
        $result = $this->generatorReturning($this->balancedEnhancementResponse())->generate(
            [$this->atom()], 'fishaudio:english', 'ja-JP-Wavenet-C',
        );
        $units = $result->units->all();
        $active = false;
        $recognitionStarts = [];
        foreach ($units as $index => $unit) {
            if ($unit instanceof DailyAudioAmbienceBoundary) {
                $active = $unit->operation !== 'end';
                if ($unit->operation === 'start' && $units[$index + 2]->audioType() === 'L2') {
                    $recognitionStarts[] = $units[$index + 1]->audioPauseSeconds();
                }
            }
            if ($unit->audioType() === 'narration_L1') {
                $this->assertFalse($active, 'English must stay outside background spans.');
            }
            if ($unit instanceof AudioCueUnit && $unit->cue === AudioCue::TwoToneChime) {
                $this->assertFalse($active, 'The old background must finish before the chime.');
                $this->assertSame(2.0, $units[$index + 1]->audioPauseSeconds());
            }
        }
        $this->assertSame([1.65, 3.65, 3.65, 3.65, 3.65], $recognitionStarts);
    }

    public static function recognitionResponses(): array
    {
        return [
            'fallback' => [['items' => []]],
            'enhanced' => [['items' => [[
                'cardId' => 'card-1',
                'englishCue' => 'prices',
                'anchor' => [
                    'japanese' => '物価が高いです。',
                    'reading' => '物価[ぶっか]が高[たか]いです。',
                    'english' => 'Prices are high.',
                ],
            ]]]],
        ];
    }

    public function test_one_failed_enhancement_batch_does_not_erase_other_batches(): void
    {
        Log::spy();
        $openAi = $this->mock(OpenAiStudyCardGenerator::class);
        $openAi->shouldReceive('generateJson')
            ->once()
            ->ordered()
            ->andReturn(json_encode([
                'items' => [[
                    'cardId' => 'card-1',
                    'englishCue' => 'to win',
                    'anchor' => [
                        'japanese' => '昨日、試合に勝ちました。',
                        'reading' => '昨日[きのう]、試合[しあい]に勝[か]ちました。',
                        'english' => 'I won the game yesterday.',
                    ],
                ]],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $openAi->shouldReceive('generateJson')
            ->once()
            ->ordered()
            ->andThrow(new RuntimeException('provider detail must stay internal'));

        $atoms = collect(range(1, 6))->map(fn (int $index): DailyAudioLearningAtom => $this->atom([
            'cardId' => "card-{$index}",
            'targetText' => $index === 1 ? '勝つ' : "ことば{$index}",
            'english' => $index === 1 ? 'to win' : "word {$index}",
            'reading' => null,
        ]));

        $result = (new DailyAudioDrillScriptGenerator($openAi))->generate(
            $atoms,
            'fishaudio:english',
            'ja-JP-Wavenet-C',
        );

        $this->assertSame(1, $result->metadata['enhancedAtomCount']);
        $this->assertSame(1, $result->metadata['generatedPromptCount']);
        $this->assertSame(5, $result->metadata['fallbackPromptCount']);
        $this->assertSame(6, $result->metadata['totalPromptCount']);
        $this->assertTrue(collect($result->scriptUnits())
            ->where('type', 'L2')
            ->contains('text', '昨日、試合に勝ちました。'));
        $this->assertTrue(collect($result->scriptUnits())
            ->where('type', 'L2')
            ->contains('text', 'ことば6'));
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(function (string $message, array $context): bool {
                return str_contains($message, 'deterministic fallbacks')
                    && $context === [
                        'card_count' => 1,
                        'exception' => RuntimeException::class,
                    ];
            });
    }

    public function test_it_uses_a_generated_english_cue_when_the_card_definition_is_mixed_language(): void
    {
        $generator = $this->generatorReturning([
            'items' => [[
                'cardId' => 'card-1',
                'englishCue' => 'to eat',
            ]],
        ]);

        $result = $generator->generate(
            [$this->atom([
                'targetText' => '食べる',
                'reading' => '食[た]べる',
                'english' => '食べるto eat',
            ])],
            'fishaudio:english',
            'ja-JP-Wavenet-C',
        );
        $narration = collect($result->scriptUnits())
            ->where('type', 'narration_L1')
            ->pluck('text')
            ->implode(' ');

        $this->assertStringContainsString('How do you say "to eat"?', $narration);
        $this->assertDoesNotMatchRegularExpression(
            '/[\x{3040}-\x{30ff}\x{3400}-\x{9fff}]/u',
            $narration,
        );
        $this->assertSame(1, $result->metadata['fallbackPromptCount']);
        $this->assertSame(0, $result->metadata['missingCueCount']);
    }

    public function test_variations_only_enhancement_keeps_a_literal_target_prompt(): void
    {
        $generator = $this->generatorReturning([
            'items' => [[
                'cardId' => 'card-1',
                'englishCue' => 'prices',
                'anchor' => [
                    'japanese' => 'この町は物価が高いです。',
                    'english' => 'The cost of living is high in this town.',
                ],
                'grammarSubstitutions' => [[
                    'japanese' => '大阪は物価が安いです。',
                    'reading' => '大阪[おおさか]は物価[ぶっか]が安[やす]いです。',
                    'english' => 'The cost of living is low in Osaka.',
                ]],
            ]],
        ]);

        $result = $generator->generate(
            [$this->atom()],
            'fishaudio:english',
            'ja-JP-Wavenet-C',
        );
        $l2Text = collect($result->scriptUnits())->where('type', 'L2')->pluck('text');

        $this->assertTrue($l2Text->contains('物価'));
        $this->assertTrue($l2Text->contains('大阪は物価が安いです。'));
        $this->assertFalse($l2Text->contains('この町は物価が高いです。'));
        $this->assertSame(1, $result->metadata['enhancedAtomCount']);
        $this->assertSame(1, $result->metadata['generatedPromptCount']);
        $this->assertSame(1, $result->metadata['fallbackPromptCount']);
        $this->assertSame(2, $result->metadata['totalPromptCount']);
    }

    public function test_it_normalizes_inline_furigana_and_deduplicates_repeated_prompts(): void
    {
        $generator = $this->generatorReturning([
            'items' => [
                [
                    'cardId' => 'card-1',
                    'englishCue' => 'went to Hokkaido',
                    'anchor' => [
                        'japanese' => '北海道[ほっかいどう]に行(い)きました。',
                        'english' => 'I went to Hokkaido.',
                    ],
                ],
                [
                    'cardId' => 'card-2',
                    'englishCue' => 'went to Hokkaido',
                    'anchor' => [
                        'japanese' => '北海道[ほっかいどう]に行(い)きました。',
                        'english' => 'I went to Hokkaido.',
                    ],
                ],
            ],
        ]);

        $result = $generator->generate(
            [
                $this->atom(['cardId' => 'card-1']),
                $this->atom(['cardId' => 'card-2']),
            ],
            'fishaudio:english',
            'ja-JP-Wavenet-C',
        );
        $l2Units = collect($result->scriptUnits())->where('type', 'L2');

        $this->assertCount(6, $l2Units);
        $this->assertSame(
            ['北海道に行きました。'],
            $l2Units->pluck('text')->unique()->values()->all(),
        );
        $this->assertSame(
            ['北海道[ほっかいどう]に行[い]きました。'],
            $l2Units->pluck('reading')->unique()->values()->all(),
        );
        $this->assertSame(1, $result->metadata['totalPromptCount']);
    }

    public function test_it_bounds_atoms_and_enhances_them_in_five_card_batches(): void
    {
        $openAi = $this->mock(OpenAiStudyCardGenerator::class);
        $openAi->shouldReceive('generateJson')
            ->times(10)
            ->andReturn(json_encode(['items' => []], JSON_THROW_ON_ERROR));
        $atoms = collect(range(1, 55))->map(fn (int $index): DailyAudioLearningAtom => $this->atom([
            'cardId' => "card-{$index}",
            'targetText' => "ことば{$index}",
            'english' => "word {$index}",
            'reading' => null,
        ]));

        $result = (new DailyAudioDrillScriptGenerator($openAi))->generate(
            $atoms,
            'fishaudio:english',
            'ja-JP-Wavenet-C',
            targetDurationMinutes: 60,
        );
        $l2Text = collect($result->scriptUnits())->where('type', 'L2')->pluck('text');

        // Longer transitions mean fewer than 50 prompts fit, but enhancement still caps at 50 atoms.
        $this->assertSame(50, $result->metadata['availablePromptCount']);
        $this->assertLessThan(50, $result->metadata['totalPromptCount']);
        $this->assertTrue($l2Text->contains('ことば1'));
        $this->assertFalse($l2Text->contains('ことば51'));
    }

    #[DataProvider('editionDurationProvider')]
    public function test_it_budgets_prompts_to_the_requested_edition_duration(
        int $targetDurationMinutes,
    ): void {
        $openAi = $this->mock(OpenAiStudyCardGenerator::class);
        $openAi->shouldReceive('generateJson')
            ->times(6)
            ->andReturn(json_encode(['items' => []], JSON_THROW_ON_ERROR));
        $atoms = collect(range(1, 30))->map(fn (int $index): DailyAudioLearningAtom => $this->atom([
            'cardId' => "card-{$index}",
            'targetText' => "長い日本語の練習文を声に出して繰り返します{$index}",
            'english' => "This is a deliberately longer English practice cue number {$index} for accurate audio timing",
            'reading' => null,
            'exampleJp' => "別の長い日本語の例文を使って時間を正確に見積もります{$index}",
            'exampleEn' => "This second deliberately longer example sentence improves the duration estimate number {$index}",
        ]));

        $result = (new DailyAudioDrillScriptGenerator($openAi))->generate(
            $atoms,
            'fishaudio:english',
            'ja-JP-Wavenet-C',
            $targetDurationMinutes,
        );

        $this->assertSame($targetDurationMinutes, $result->metadata['targetDurationMinutes']);
        $this->assertEqualsWithDelta(
            $targetDurationMinutes * 60,
            $result->metadata['estimatedDurationSeconds'],
            // A complete pair with two long thinking windows now takes about 110 seconds.
            // The nearest whole prompt can therefore land almost a minute from the target.
            60,
        );
        $this->assertFalse($result->metadata['durationContentExhausted']);
        $this->assertLessThan(
            $result->metadata['availablePromptCount'],
            $result->metadata['totalPromptCount'],
        );
    }

    public static function editionDurationProvider(): array
    {
        return [
            '15-minute edition' => [15],
            '30-minute edition' => [30],
            '45-minute edition' => [45],
            '60-minute edition' => [60],
        ];
    }

    public function test_it_reports_missing_cues_without_sending_mixed_language_to_the_narrator(): void
    {
        $generator = $this->generatorReturning(['items' => []]);

        $result = $generator->generate(
            [$this->atom(['english' => '食べるto eat', 'exampleEn' => null])],
            'fishaudio:english',
            'ja-JP-Wavenet-C',
        );

        $this->assertSame(1, $result->metadata['missingCueCount']);
        $this->assertSame(0, $result->metadata['totalPromptCount']);
        $this->assertSame(0, $result->metadata['l2UnitCount']);
    }

    public function test_it_requires_atoms_and_both_voice_roles(): void
    {
        $openAi = $this->mock(OpenAiStudyCardGenerator::class);
        $openAi->shouldNotReceive('generateJson');
        $generator = new DailyAudioDrillScriptGenerator($openAi);

        try {
            $generator->generate([], 'narrator', 'speaker');
            $this->fail('Expected empty atoms to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'Daily Audio Practice needs at least one eligible study card.',
                $exception->getMessage(),
            );
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('requires narrator and speaker voice IDs');
        $generator->generate([$this->atom()], 'narrator', '');
    }

    public function test_script_units_reject_invalid_shapes_at_construction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('positive duration');

        DailyAudioScriptUnit::pause(0);
    }

    /** @return array<string, mixed> */
    private function balancedEnhancementResponse(): array
    {
        return [
            'items' => [[
                'cardId' => 'card-1',
                'englishCue' => 'prices',
                'anchor' => [
                    'japanese' => 'この町は物価が高いです。',
                    'reading' => 'この町[まち]は物価[ぶっか]が高[たか]いです。',
                    'english' => 'The cost of living is high in this town.',
                ],
                'grammarSubstitutions' => [
                    [
                        'japanese' => '東京は物価が高いです。',
                        'reading' => 'Tokyo wa bukka ga takai desu.',
                        'english' => 'Prices are high in Tokyo.',
                    ],
                    [
                        'japanese' => '大阪は物価が安いです。',
                        'reading' => '大阪[おおさか]は物価[ぶっか]が安[やす]いです。',
                        'english' => 'Prices are low in Osaka.',
                    ],
                    [
                        'japanese' => '京都は家賃が高いです。',
                        'reading' => '京都[きょうと]は家賃[やちん]が高[たか]いです。',
                        'english' => 'Rent is high in Kyoto.',
                    ],
                ],
                'formTransforms' => [
                    [
                        'japanese' => '物価が高くなりました。',
                        'reading' => '物価[ぶっか]が高[たか]くなりました。',
                        'english' => 'The cost of living became high.',
                    ],
                    [
                        'japanese' => '物価が下がりませんでした。',
                        'english' => 'The cost of living did not go down.',
                    ],
                    [
                        'japanese' => '物価は高くありません。',
                        'reading' => '物価[ぶっか]は高[たか]くありません。',
                        'english' => 'The cost of living is not high.',
                    ],
                ],
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $response
     * @param  null|callable(string, string, ?string, ?string): bool  $assertRequest
     */
    private function generatorReturning(
        array $response,
        ?callable $assertRequest = null,
    ): DailyAudioDrillScriptGenerator {
        $openAi = $this->mock(OpenAiStudyCardGenerator::class);
        $expectation = $openAi->shouldReceive('generateJson')->once();
        if ($assertRequest !== null) {
            $expectation->withArgs($assertRequest);
        }
        $expectation->andReturn(json_encode(
            $response,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        ));

        return new DailyAudioDrillScriptGenerator($openAi);
    }

    /** @param array{cardId?: string, targetText?: string, reading?: string|null, english?: string, exampleJp?: string|null, exampleEn?: string|null} $overrides */
    private function atom(array $overrides = []): DailyAudioLearningAtom
    {
        return new DailyAudioLearningAtom(...array_replace([
            'cardId' => 'card-1',
            'cardType' => 'recognition',
            'targetText' => '物価',
            'reading' => '物価[ぶっか]',
            'english' => 'prices',
            'exampleJp' => null,
            'exampleEn' => null,
            'deckName' => 'Japanese',
            'noteType' => 'Core',
        ], $overrides));
    }
}
