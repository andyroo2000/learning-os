<?php

namespace Tests\Feature\JournalPractice;

use App\Domain\JournalPractice\Services\PracticeAnswerCheck;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PracticeAnswerCheckTest extends TestCase
{
    public static function verdicts(): array
    {
        return [
            'accepted' => ['completed', '{"verdict":"accept"}', true],
            'deferred' => ['completed', '{"verdict":"tutor"}', false],
            'unknown' => ['completed', '{"verdict":"probably"}', false],
            'incomplete' => ['incomplete', '{"verdict":"accept"}', false],
            'malformed' => ['completed', 'accept', false],
            'unexpected field' => ['completed', '{"verdict":"accept","uncertain":true}', false],
        ];
    }

    #[DataProvider('verdicts')]
    public function test_only_an_explicit_complete_acceptance_uses_the_fast_path(string $status, string $content, bool $accept): void
    {
        config(['services.openai.api_key' => 'test']);
        $exercise = PracticeFixture::lesson()['exercise'];
        Http::fake(['*' => Http::response(['status' => $status, 'output' => [['type' => 'message',
            'content' => [['type' => 'output_text', 'text' => $content]]]]])]);
        $this->assertSame($accept, (new PracticeAnswerCheck)->accepts($exercise, '答え'));
        unset($exercise['rubric']['reinforcement']);
        Http::assertSent(fn (Request $request) => $request['model'] === 'gpt-6-luna' && $request['store'] === false
            && json_decode($request['input'][1]['content'], true) === ['exercise' => $exercise, 'learnerAnswer' => '答え']);
    }

    public function test_disabled_checker_and_missing_credentials_skip_the_network(): void
    {
        Http::fake();
        $grader = new PracticeAnswerCheck;
        $exercise = PracticeFixture::lesson()['exercise'];
        config(['services.openai.api_key' => 'test', 'journal.practice_check_model' => '']);
        $this->assertFalse($grader->accepts($exercise, '答え'));
        config(['services.openai.api_key' => '', 'journal.practice_check_model' => 'gpt-6-luna']);
        $this->assertFalse($grader->accepts($exercise, '答え'));
        Http::assertNothingSent();
    }

    public function test_unavailable_checker_defers_to_the_tutor(): void
    {
        config(['services.openai.api_key' => 'test']);
        Http::fake(['*' => Http::failedConnection()]);
        $this->assertFalse((new PracticeAnswerCheck)->accepts(PracticeFixture::lesson()['exercise'], '答え'));
    }
}
