<?php

namespace Tests\Feature\JournalPractice;

use App\Domain\JournalPractice\Services\PracticeAnswerCheck;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class JevAnswerCheckTest extends TestCase
{
    public static function scores(): array
    {
        return ['cutoff' => [0.87, true], 'below' => [0.869, false], 'maximum' => [1, true],
            'text' => ['0.99', false], 'missing' => [null, false], 'out of range' => [1.1, false]];
    }

    #[DataProvider('scores')]
    public function test_judges_with_context_and_calls_luna_only_when_needed(mixed $score, bool $accepted): void
    {
        config(['journal.jev_key' => 'test', 'services.openai.api_key' => 'luna-test']);
        Http::fake(['api.typesafe.ai/*' => Http::response(['answers' => ['clearly_correct' => ['noul' => $score]]]),
            '*' => Http::response(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [
                ['type' => 'output_text', 'text' => '{"verdict":"accept"}']]]]])]);
        $exercise = PracticeFixture::lesson()['exercise'];
        $this->assertTrue((new PracticeAnswerCheck)->accepts($exercise, 'とても面白かったです。'));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.typesafe.ai/v1/systemone'
            && $r['state']['context'] === $exercise['blocks'] && $r['state']['criteria'] === $exercise['rubric']['criteria']);
        Http::assertSentCount($accepted ? 1 : 2);
    }

    public static function failures(): array
    {
        return [['network'], ['server'], ['exception']];
    }

    #[DataProvider('failures')]
    public function test_jev_outage_defers_to_luna(string $failure): void
    {
        config(['journal.jev_key' => 'test', 'services.openai.api_key' => 'test']);
        $response = match ($failure) {
            'network' => Http::failedConnection(),
            'server' => Http::response([], 503),
            'exception' => static fn () => throw new \RuntimeException('Provider unavailable'),
        };
        Http::fake(['api.typesafe.ai/*' => $response, '*' => Http::response(['status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"verdict":"accept"}']]]]])]);
        $this->assertTrue((new PracticeAnswerCheck)->accepts(PracticeFixture::lesson()['exercise'], '別の答え'));
    }
}
