<?php

namespace Tests\Unit\Support;

use App\Support\Audio\JevAudioPilot;
use App\Support\Audio\OpenAiSpeechDeliveryClassifier;
use App\Support\Audio\SpeechDeliveryStyle;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class JevAudioPilotTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['journal.jev_key' => 'test', 'daily_audio.jev_style' => true]);
        Http::preventStrayRequests();
    }

    public function test_style_cache_separates_pilot_results_from_the_existing_classifier(): void
    {
        $classifier = app(OpenAiSpeechDeliveryClassifier::class);
        $pilot = $classifier->promptFingerprint();
        config(['daily_audio.jev_style' => false]);
        self::assertNotSame($pilot, $classifier->promptFingerprint());
    }

    public static function decisions(): array
    {
        return [
            'inclusive' => [.75, 'warm', 1],
            'uncertain' => [.74, 'warm', 2],
            'unknown style' => [.99, 'other', 2],
            'malformed' => ['0.99', 'warm', 2],
        ];
    }

    #[DataProvider('decisions')]
    public function test_style_falls_back_when_needed(mixed $confidence, string $choice, int $requests): void
    {
        Http::fake([
            config('journal.jev_endpoint') => Http::response(['answers' => ['style' => compact('confidence', 'choice')]]),
            '*/responses' => Http::response(['status' => 'completed', 'output' => [['content' => [
                ['type' => 'output_text', 'text' => '{"style":"sad"}'],
            ]]]]),
        ]);
        $style = app(OpenAiSpeechDeliveryClassifier::class)->classify('またね。', 'test');
        self::assertSame($requests === 1 ? SpeechDeliveryStyle::Warm : SpeechDeliveryStyle::Sad, $style);
        Http::assertSentCount($requests);
    }

    public function test_either_semantic_check_can_flag_a_pair_and_errors_do_not_flag(): void
    {
        $responses = Http::sequence();
        foreach ([[.85, 0], [0, .90], [.84, .89], [2, null]] as [$general, $contrast]) {
            $responses->push(['answers' => ['cues' => ['noul' => $general], 'contrast' => ['noul' => $contrast]]]);
        }
        $responses->pushStatus(503);
        Http::fake([config('journal.jev_endpoint') => $responses]);
        foreach ([true, true, false, false, false] as $expected) {
            self::assertSame($expected, app(JevAudioPilot::class)->flags('買えなかった。', "I didn't buy it."));
        }
    }
}
