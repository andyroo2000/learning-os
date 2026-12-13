<?php

namespace Tests\Feature\Learn;

use App\Domain\Learn\Models\LearnSession;
use App\Domain\Learn\Support\LearnCatalog;
use App\Domain\Learn\Support\LearnTutorContract;
use Illuminate\Http\Client\Factory;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

class LearnMessageTest extends LearnFeatureTestCase
{
    private function openLesson(string $lesson = 'quartet-1-rashii'): array
    {
        $this->signIn();
        $this->withoutMiddleware(ThrottleRequests::class);
        config()->set('services.openai.api_key', 'local-test-key');
        config()->set('services.openai.base_url', 'https://api.openai.com/v1');

        return $this->postJson('/api/learn/lessons/'.$lesson.'/session')->assertOk()->json('data');
    }

    private function turn(array $session, string $action, ?string $text = null): TestResponse
    {
        return $this->postJson('/api/learn/sessions/'.$session['id'].'/turn', [
            'action' => $action, 'text' => $text, 'expectedVersion' => $session['version'], 'requestId' => (string) Str::uuid(),
        ]);
    }

    private function feedback(string $kind, string $reading = ''): array
    {
        return ['kind' => $kind, 'message' => 'Does that make sense?', 'segments' => $reading === '' ? [] : [[
            'reading' => $reading, 'kind' => 'plain', 'suggestionReading' => null,
            'explanationReading' => null, 'replacementReading' => null,
        ]]];
    }

    private function provider(array $feedback): void
    {
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [
            ['type' => 'output_text', 'text' => json_encode($feedback, JSON_THROW_ON_ERROR)],
        ]]]])]);
    }

    public function test_inferred_questions_do_not_unlock_progress_but_tentative_answers_do(): void
    {
        $session = $this->openLesson();
        LearnSession::findOrFail($session['id'])->forceFill(['state' => [
            'phase' => 'exercise', 'index' => 0, 'answered' => false, 'turns' => [],
        ]])->save();
        $this->provider($this->feedback('clarify'));
        $session = $this->turn($session, 'message', 'What does indirect mean?')->assertOk()
            ->assertJsonPath('data.state.answered', false)->assertJsonPath('data.state.turns.0.kind', 'clarify')
            ->assertJsonPath('data.state.turns.0.segments', [])->json('data');
        $this->turn($session, 'next')->assertUnprocessable();
        $answer = "  They heard it from a friend?\n";
        $this->provider($this->feedback('answer', $answer));
        $session = $this->turn($session, 'message', $answer)->assertOk()
            ->assertJsonPath('data.state.answered', true)->assertJsonPath('data.state.index', 0)
            ->assertJsonPath('data.state.turns.1.kind', 'answer')->assertJsonPath('data.state.turns.1.text', $answer)->json('data');
        $this->provider($this->feedback('clarify'));
        $session = $this->turn($session, 'message', 'Can you explain a little more?')->assertOk()
            ->assertJsonPath('data.state.answered', true)->assertJsonPath('data.state.index', 0)->json('data');
        $this->turn($session, 'next')->assertOk()->assertJsonPath('data.state.index', 1);
    }

    public function test_mixed_answers_and_questions_keep_exact_source_annotations(): void
    {
        $text = '来るんだらしい。 Why is んだ wrong?';
        $output = $this->feedback('answer');
        $output['segments'] = [
            ['reading' => '来[く]るんだらしい。', 'kind' => 'correction', 'suggestionReading' => '来[く]るらしい。',
                'explanationReading' => 'Connect the plain form directly.', 'replacementReading' => '来[く]るらしい。'],
            ['reading' => ' Why is んだ wrong?', 'kind' => 'plain', 'suggestionReading' => null,
                'explanationReading' => null, 'replacementReading' => null],
        ];
        $result = LearnTutorContract::validate($text, 'message', $output);
        $this->assertSame('answer', $result['kind']);
        $this->assertSame($text, implode('', array_column($result['segments'], 'text')));
        $this->assertSame('plain', $result['segments'][1]['kind']);
        $this->assertArrayNotHasKey('correctedText', $result);
    }

    public function test_messages_outside_questions_cannot_become_answers_even_if_provider_misclassifies(): void
    {
        $session = $this->openLesson();
        foreach (['ready', 'complete'] as $phase) {
            LearnSession::findOrFail($session['id'])->forceFill(['state' => [
                'phase' => $phase, 'index' => 0, 'answered' => false, 'turns' => [],
            ]])->save();
            $this->provider($this->feedback('answer', 'Thanks!'));
            $session = $this->turn($session, 'message', 'Thanks!')->assertOk()
                ->assertJsonPath('data.state.phase', $phase)->assertJsonPath('data.state.answered', false)
                ->assertJsonPath('data.state.turns.0.kind', 'clarify')->assertJsonPath('data.state.turns.0.segments', [])->json('data');
        }
    }

    public function test_a_clear_acknowledgement_after_a_question_opens_the_matching_practice(): void
    {
        foreach (app(LearnCatalog::class)->all() as $lesson) {
            foreach ($lesson['checks'] as $step) {
                $this->assertSame('Does that make sense so far?', $step['prompt']);
            }
        }
        $session = $this->openLesson();
        $this->provider($this->feedback('clarify'));
        $session = $this->turn($session, 'message', 'Not quite. What does indirect mean?')->assertOk()
            ->assertJsonPath('data.state.answered', false)->json('data');
        $this->assertSame(0, $session['state']['index']);
        $this->provider($this->feedback('acknowledge'));
        $this->turn($session, 'message', 'Yes, that makes sense.')->assertOk()
            ->assertJsonPath('data.state.phase', 'exercise')->assertJsonPath('data.prompt.id', 'rumor')
            ->assertJsonPath('data.state.answered', false)->assertJsonPath('data.state.turns.1.kind', 'acknowledge')
            ->assertJsonPath('data.state.turns.1.segments', [])->assertJsonPath('data.state.turns.1.prompt.id', 'meaning');
        Http::assertSentCount(1);
    }

    public function test_hai_advances_nara_once_even_on_retry_and_keeps_the_original_prompt(): void
    {
        $session = $this->openLesson('quartet-1-nara');
        Http::fake();
        $url = '/api/learn/sessions/'.$session['id'];
        $input = ['action' => 'message', 'text' => 'はい', 'requestId' => (string) Str::uuid(), 'expectedVersion' => $session['version']];
        $result = $this->postJson($url.'/turn', $input)->assertOk()->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.stepIndex', 1)->assertJsonPath('data.state.phase', 'exercise')
            ->assertJsonPath('data.prompt.id', 'nara-1')->assertJsonPath('data.state.answered', false)
            ->assertJsonPath('data.state.turns.0.stepKey', 'check:0')->assertJsonPath('data.state.turns.0.prompt.id', 'library')
            ->assertJsonPath('data.state.turns.0.text', 'はい')->assertJsonPath('data.state.turns.0.kind', 'acknowledge')
            ->assertJsonCount(1, 'data.state.turns')->json('data');
        $this->postJson($url.'/turn', $input)->assertOk()->assertJsonPath('data', $result);
        $this->turn($session, 'next')->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonPath('data', $result);
        $this->turn($result, 'next')->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_standalone_yeses_move_through_explanations_and_review_without_skipping_points(): void
    {
        $session = $this->openLesson('quartet-1-toieba');
        Http::fake();
        $session = $this->turn($session, 'message', 'Yes!')->assertOk()->assertJsonPath('data.prompt.id', 'sushi')
            ->assertJsonPath('data.state.index', 1)->assertJsonPath('data.state.answered', false)->json('data');
        $session = $this->turn($session, 'previous')->assertOk()->assertJsonPath('data.prompt.id', 'sapporo')
            ->assertJsonPath('data.state.answered', true)->json('data');
        $session = $this->turn($session, 'message', " はい。\n")->assertOk()->assertJsonPath('data.state.index', 1)
            ->assertJsonPath('data.state.turns.1.text', " はい。\n")->json('data');
        foreach (['languages', 'winter'] as $id) {
            $session = $this->turn($session, 'message', 'yes')->assertOk()->assertJsonPath('data.prompt.id', $id)->json('data');
        }
        $session = $this->turn($session, 'message', 'はい！')->assertOk()->assertJsonPath('data.state.phase', 'complete')->json('data');
        $session = $this->turn($session, 'review')->assertOk()->json('data');
        $this->turn($session, 'message', 'yes')->assertOk()->assertJsonPath('data.state.turns.5.stepKey', 'review:1:0')
            ->assertJsonPath('data.state.reviewing', true)->assertJsonPath('data.prompt.id', 'sushi');
        Http::assertNothingSent();
    }

    public function test_qualified_or_uncertain_yeses_use_the_tutor_and_keep_the_current_explanation(): void
    {
        $session = $this->openLesson();
        $this->provider($this->feedback('clarify'));
        foreach (['Yes, but why?', 'はい、でも違いは何ですか？', 'はい？', 'Yes...'] as $index => $text) {
            $session = $this->turn($session, 'message', $text)->assertOk()->assertJsonPath('data.state.phase', 'check')
                ->assertJsonPath('data.state.index', 0)->assertJsonPath('data.state.answered', false)
                ->assertJsonPath("data.state.turns.$index.kind", 'clarify')->json('data');
        }
        Http::assertSentCount(4);
    }

    public function test_acknowledging_a_workbook_prompt_never_counts_as_attempting_it(): void
    {
        $session = $this->openLesson();
        LearnSession::findOrFail($session['id'])->forceFill(['state' => [
            'phase' => 'exercise', 'index' => 0, 'answered' => false, 'turns' => [],
        ]])->save();
        $this->provider($this->feedback('acknowledge'));
        $session = $this->turn($session, 'message', 'Yes, that makes sense.')->assertOk()
            ->assertJsonPath('data.state.answered', false)->assertJsonPath('data.state.turns.0.kind', 'clarify')->json('data');
        $this->turn($session, 'next')->assertUnprocessable();
    }

    public function test_missing_intent_is_rejected_without_saving_or_unlocking_the_lesson(): void
    {
        $session = $this->openLesson();
        $feedback = $this->feedback('answer', 'Apparently.');
        unset($feedback['kind']);
        $this->provider($feedback);
        $this->turn($session, 'message', 'Apparently.')->assertStatus(503);
        Http::assertSentCount(2);
        $saved = LearnSession::findOrFail($session['id']);
        $this->assertFalse($saved->state['answered']);
        $this->assertSame([], $saved->state['turns']);
        $this->assertNull($saved->pending_request_id);
        $this->turn($session, 'message', '   ')->assertUnprocessable();
    }
}
