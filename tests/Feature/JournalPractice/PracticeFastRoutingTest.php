<?php

namespace Tests\Feature\JournalPractice;

use App\Domain\JournalPractice\Services\PracticeAnswerCheck;
use App\Domain\JournalPractice\Services\PracticeProvider;
use Illuminate\Support\Facades\Http;

class PracticeFastRoutingTest extends PracticeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openai.api_key' => 'test', 'services.openai.base_url' => 'https://example.test',
            'journal.practice_fast_model' => 'gpt-6-luna', 'journal.model' => 'gpt-6.1-sol']);
    }

    private function response(array $output): array
    {
        return ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [
            ['type' => 'output_text', 'text' => json_encode($output, JSON_THROW_ON_ERROR)],
        ]]]];
    }

    private function routes(): array
    {
        return Http::recorded()->map(fn ($pair) => [$pair[0]['model'], $pair[0]['reasoning']['effort']])->all();
    }

    public function test_valid_fast_topics_are_published_without_another_call(): void
    {
        Http::fakeSequence()->push($this->response(PracticeFixture::topics()));
        $this->prepare($this->source())->assertOk()->assertJsonPath('data.state.topics.0.id', 'point-1');
        $this->assertSame([['gpt-6-luna', 'low']], $this->routes());
    }

    public function test_ungrounded_fast_topics_fall_back_to_validated_tutor_output(): void
    {
        $invalid = PracticeFixture::topics();
        $invalid['topics'][0]['sourceIndexes'] = [999];
        Http::fakeSequence()->push($this->response($invalid))->push($this->response(PracticeFixture::topics()));
        $this->prepare($this->source())->assertOk()->assertJsonPath('data.state.topics.0.sourceIndexes', [0]);
        $this->assertSame([['gpt-6-luna', 'low'], ['gpt-6.1-sol', 'medium']], $this->routes());
    }

    public function test_feedback_provider_error_falls_back_to_tutor_with_original_answer(): void
    {
        $session = $this->exercise();
        app()->forgetInstance(PracticeProvider::class);
        $this->mock(PracticeAnswerCheck::class)->shouldReceive('accepts')->once()->andReturn(false);
        $text = 'たのしかったです。';
        Http::fakeSequence()->push([], 503)->push($this->response(PracticeFixture::feedback($text)));
        $this->turn($session, 'answer', ['text' => $text])->assertOk()->assertJsonPath('data.state.phase', 'feedback')
            ->assertJsonPath('data.state.turns.1.text', $text);
        $this->assertSame([['gpt-6-luna', 'low'], ['gpt-6.1-sol', 'medium']], $this->routes());
    }
}
