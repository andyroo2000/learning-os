<?php

namespace Tests\Feature\JournalPractice;

use App\Domain\JournalPractice\Services\PracticeAnswerCheck;
use App\Domain\JournalPractice\Services\PracticeProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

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

    public function test_disabling_the_fast_model_uses_the_configured_tutor_directly(): void
    {
        config(['journal.practice_fast_model' => '']);
        Http::fakeSequence()->push($this->response(PracticeFixture::topics()));
        $this->prepare($this->source())->assertOk()->assertJsonPath('data.state.topics.0.id', 'point-1');
        $this->assertSame([['gpt-6.1-sol', 'medium']], $this->routes());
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

    public function test_fast_topic_schema_grounds_labels_in_kana_and_fallback_accepts_annotated_kanji(): void
    {
        Log::spy();
        $bare = PracticeFixture::topics();
        $bare['topics'][0]['title'] = 'Destination with 行く';
        $annotated = $bare;
        $annotated['topics'][0]['title'] = 'Destination with 行[い]く';
        Http::fakeSequence()->push($this->response($bare))->push($this->response($annotated));

        $this->prepare($this->source())->assertOk()->assertJsonPath('data.state.topics.0.title', $annotated['topics'][0]['title']);
        Log::shouldHaveReceived('info')->with('Journal Practice tutor fallback', ['stage' => 'topics', 'reason' => 'validation'])->once();
        [$fast, $tutor] = Http::recorded()->map(fn ($pair) => $pair[0]['text']['format']['schema']['properties']['topics']['items']['properties'])->all();
        foreach (['title', 'reason', 'target'] as $field) {
            $pattern = '/'.$fast[$field]['pattern'].'/u';
            $this->assertSame(1, preg_match($pattern, 'Destination with いく'));
            $this->assertSame(0, preg_match($pattern, 'Destination with 行く'));
            $this->assertArrayNotHasKey('pattern', $tutor[$field]);
        }
    }

    public function test_disabling_fast_feedback_preserves_fast_topic_extraction(): void
    {
        config(['journal.practice_fast_feedback' => false]);
        $text = 'たのしかったです。';
        Http::fakeSequence()->push($this->response(PracticeFixture::topics()))->push($this->response(PracticeFixture::feedback($text)));
        $this->prepare($this->source())->assertOk()->assertJsonPath('data.state.topics.0.id', 'point-1');
        $session = $this->exercise();
        app()->forgetInstance(PracticeProvider::class);
        $this->mock(PracticeAnswerCheck::class)->shouldReceive('accepts')->once()->andReturn(false);
        $this->turn($session, 'answer', ['text' => $text])->assertOk()->assertJsonPath('data.state.phase', 'feedback');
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
