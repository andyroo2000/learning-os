<?php

namespace Tests\Feature\Learn;

use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

class LearnGuidedPracticeTest extends LearnFeatureTestCase
{
    private function open(string $lesson = 'nara'): array
    {
        $this->signIn();
        $this->withoutMiddleware(ThrottleRequests::class);
        config()->set('services.openai.api_key', 'local-test-key');
        config()->set('services.openai.base_url', 'https://api.openai.com/v1');

        // A deliberately overconfident tutor proves the server protects questions during an offer.
        Http::fake(function ($request) {
            $context = json_decode($request['input'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
            $answer = $context['text'];
            $feedback = ['kind' => 'answer', 'accepted' => $answer !== 'retry', 'message' => 'The noun connects directly.',
                'segments' => [['kind' => 'plain', 'reading' => $answer, 'suggestionReading' => null,
                    'explanationReading' => null, 'replacementReading' => null]]];

            return Http::response(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [
                ['type' => 'output_text', 'text' => json_encode($feedback, JSON_THROW_ON_ERROR)],
            ]]]]);
        });

        return $this->postJson('/api/learn/lessons/quartet-1-'.$lesson.'/session')->assertOk()->json('data');
    }

    private function turn(array $session, string $action, ?string $text = null, array $options = []): TestResponse
    {
        $guided = $action === 'message' ? ['guided' => true] : [];

        return $this->postJson('/api/learn/sessions/'.$session['id'].'/turn', [
            'action' => $action, 'text' => $text, 'expectedVersion' => $session['version'],
            'requestId' => (string) Str::uuid(), ...$guided, ...$options,
        ]);
    }

    public function test_an_offer_survives_questions_reload_and_replay_then_the_only_exercise_advances(): void
    {
        $session = $this->open();
        $this->turn($session, 'practice')->assertUnprocessable();
        $this->turn($session, 'skipPractice')->assertUnprocessable();
        $this->turn($session, 'message', 'Yes', ['guided' => 'false'])->assertUnprocessable();
        $session = $this->turn($session, 'message', 'Yes')->assertOk()->assertJsonPath('data.prompt.id', 'library')
            ->assertJsonPath('data.state.practiceOffer', 'start')->assertJsonPath('data.state.turns.0.practiceOffer', 'start')
            ->assertJsonPath('data.nextStep.prompt.id', 'work')->assertJsonPath('data.nextStep.stepIndex', 2)->json('data');
        $session = $this->turn($session, 'message', 'Can I use a noun?')->assertOk()
            ->assertJsonPath('data.state.turns.1.kind', 'clarify')->assertJsonPath('data.state.practiceOffer', 'start')
            ->assertJsonMissingPath('data.state.turns.1.practiceOffer')->json('data');
        $this->getJson('/api/learn/sessions/'.$session['id'])->assertOk()->assertJsonPath('data', $session);
        $options = ['requestId' => (string) Str::uuid()];
        $exercise = $this->turn($session, 'practice', 'はい', $options)->assertOk()
            ->assertJsonPath('data.state.turns.2.text', 'はい')->assertJsonPath('data.state.turns.2.kind', 'acknowledge')
            ->assertJsonPath('data.state.turns.2.stepKey', 'check:0')->assertJsonPath('data.state.turns.2.nextStepKey', 'exercise:0')
            ->assertJsonPath('data.prompt.id', 'nara-1')->assertJsonMissingPath('data.state.practiceOffer')
            ->assertJsonPath('data.nextStep', null)->assertJsonPath('data.stepIndex', 1)->json('data');
        $this->turn($session, 'practice', 'はい', $options)->assertOk()->assertJsonPath('data', $exercise);
        $this->turn($session, 'skipPractice')->assertConflict();
        $this->turn($exercise, 'message', 'ゆうびんきょく')->assertOk()
            ->assertJsonPath('data.state.turns.3.correct', true)->assertJsonPath('data.state.turns.3.nextStepKey', 'check:1')
            ->assertJsonPath('data.prompt.id', 'work')->assertJsonPath('data.stepIndex', 2)->assertJsonMissingPath('data.state.practiceOffer');
        Http::assertSentCount(2);
        $context = json_decode(Http::recorded()->last()[0]['input'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('practiceOffer', $context['conversation'][0]);
        $this->assertArrayNotHasKey('nextStepKey', $context['conversation'][2]);
    }

    public function test_more_practice_only_offers_the_remaining_mapped_question_and_never_catches_up(): void
    {
        $session = $this->turn($this->open('toori'), 'message', 'はい')->assertOk()->json('data');
        $session = $this->turn($session, 'skipPractice')->assertOk()->assertJsonPath('data.state.turns.1.text', 'No, thanks')
            ->assertJsonPath('data.state.turns.1.nextStepKey', 'check:1')->assertJsonPath('data.prompt.id', 'matching')->json('data');
        foreach (['manner', 'heard', 'noun-plan'] as $point) {
            $session = $this->turn($session, 'next')->assertOk()->assertJsonPath('data.prompt.id', $point)->json('data');
        }
        $session = $this->turn($session, 'message', 'Yes')->assertOk()->assertJsonPath('data.stepIndex', 8)->json('data');
        $session = $this->turn($session, 'practice')->assertOk()->assertJsonPath('data.prompt.id', 'plan')
            ->assertJsonPath('data.state.turns.3.text', 'Yes, please')->assertJsonPath('data.stepIndex', 9)->json('data');
        $session = $this->turn($session, 'message', 'とおり')->assertOk()
            ->assertJsonPath('data.state.practiceOffer', 'more')->assertJsonPath('data.state.turns.4.practiceOffer', 'more')
            ->assertJsonPath('data.state.turns.4.correct', true)->assertJsonMissingPath('data.state.turns.4.nextStepKey')
            ->assertJsonPath('data.nextStep.phase', 'complete')->assertJsonPath('data.stepIndex', 9)->json('data');
        $session = $this->turn($session, 'message', 'Why?')->assertOk()->assertJsonPath('data.state.turns.5.kind', 'clarify')
            ->assertJsonPath('data.state.practiceOffer', 'more')->assertJsonPath('data.prompt.id', 'plan')->json('data');
        $session = $this->turn($session, 'practice')->assertOk()->assertJsonPath('data.prompt.id', 'test')
            ->assertJsonPath('data.stepIndex', 10)->assertJsonPath('data.state.turns.6.nextStepKey', 'exercise:5')->json('data');
        $session = $this->turn($session, 'message', 'とおり')->assertOk()->assertJsonPath('data.state.phase', 'complete')
            ->assertJsonPath('data.state.turns.7.nextStepKey', 'complete:0')->assertJsonMissingPath('data.state.practiceOffer')->json('data');
        $this->turn($session, 'practice')->assertUnprocessable();
        $session = $this->turn($session, 'review')->assertOk()->json('data');
        $this->turn($session, 'message', 'Yes')->assertOk()->assertJsonPath('data.prompt.id', 'matching')
            ->assertJsonMissingPath('data.state.practiceOffer');
    }

    public function test_existing_inline_exercises_can_opt_in_and_header_navigation_clears_choices(): void
    {
        $session = $this->turn($this->open(), 'next')->assertOk()->assertJsonPath('data.prompt.id', 'nara-1')->json('data');
        $session = $this->turn($session, 'message', 'retry')->assertOk()->assertJsonPath('data.prompt.id', 'nara-1')
            ->assertJsonMissingPath('data.state.practiceOffer')->assertJsonMissingPath('data.state.turns.0.correct')->json('data');
        $session = $this->turn($session, 'next')->assertOk()->assertJsonPath('data.prompt.id', 'work')->json('data');
        $session = $this->turn($session, 'message', 'Yes')->assertOk()->assertJsonPath('data.state.practiceOffer', 'start')->json('data');
        $session = $this->turn($session, 'next')->assertOk()->assertJsonPath('data.prompt.id', 'busy')
            ->assertJsonMissingPath('data.state.practiceOffer')->json('data');
        $session = $this->turn($session, 'message', 'Yes')->assertOk()->json('data');
        $session = $this->turn($session, 'previous')->assertOk()->assertJsonPath('data.prompt.id', 'work')
            ->assertJsonMissingPath('data.state.practiceOffer')->json('data');
        $session = $this->turn($session, 'message', 'Yes')->assertOk()->json('data');
        $session = $this->turn($session, 'workbook')->assertOk()->assertJsonMissingPath('data.state.practiceOffer')
            ->assertJsonMissingPath('data.state.guided')->json('data');
        $session = $this->turn($session, 'message', 'ゆうびんきょく')->assertOk()->assertJsonPath('data.prompt.id', 'nara-2')
            ->assertJsonMissingPath('data.state.practiceOffer')->json('data');
        $session = $this->turn($session, 'understand')->assertOk()->assertJsonPath('data.prompt.id', 'work')
            ->assertJsonMissingPath('data.state.practiceOffer')->assertJsonPath('data.state.guided', true)->json('data');
        $this->turn($session, 'next')->assertOk()->assertJsonPath('data.prompt.id', 'busy');
    }

    public function test_points_without_assigned_exercises_advance_directly_even_after_skips(): void
    {
        $session = $this->turn($this->open('tameni'), 'message', 'Yes')->assertOk()->json('data');
        $session = $this->turn($session, 'skipPractice')->assertOk()->assertJsonPath('data.prompt.id', 'travel')->json('data');
        $session = $this->turn($session, 'message', 'Yes')->assertOk()->assertJsonPath('data.prompt.id', 'records')
            ->assertJsonMissingPath('data.state.practiceOffer')->json('data');
        foreach (range(3, 9) as $index) {
            $session = $this->turn($session, 'next')->assertOk()->assertJsonPath('data.state.index', $index)->json('data');
        }
        $this->turn($session, 'message', 'Yes')->assertOk()->assertJsonPath('data.state.phase', 'complete')
            ->assertJsonMissingPath('data.state.practiceOffer');
        Http::assertNothingSent();
    }

    public function test_lesson_without_any_exercises_never_offers_practice(): void
    {
        $this->turn($this->open('toieba'), 'message', 'Yes')->assertOk()->assertJsonPath('data.prompt.id', 'sushi')
            ->assertJsonMissingPath('data.state.practiceOffer');
        Http::assertNothingSent();
    }
}
