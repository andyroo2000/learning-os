<?php

namespace Tests\Feature\JournalPractice;

use App\Domain\JournalPractice\Models\PracticeSession;
use App\Domain\JournalPractice\Services\PracticeAnswerCheck;
use App\Domain\JournalPractice\Services\PracticeProvider;
use Illuminate\Support\Str;

class PracticeRevisionTest extends PracticeTestCase
{
    private const REQUEST = 'Ask for a cookie at the café.';

    private const LABEL = 'Write cookies on the label.';

    private function lesson(bool $another): array
    {
        $lesson = PracticeFixture::lesson();
        $lesson['exercise'] = ['format' => 'situation', 'instruction' => $another ? self::LABEL : self::REQUEST, 'blocks' => [],
            'rubric' => ['objective' => 'Use katakana.', 'modelAnswer' => $another ? 'クッキー' : 'クッキーをください。',
                'alternatives' => [], 'criteria' => ['Use the requested format.']]];

        return $lesson;
    }

    private function grade(array $context): array
    {
        $this->assertSame(self::REQUEST, $context['exercise']['instruction']);
        $answer = $context['input']['text'];
        $feedback = PracticeFixture::feedback($answer);
        if ($answer === 'クッキーをおねがいします。') {
            return $feedback;
        }

        return [...$feedback, 'correct' => false, 'message' => 'Add a request phrase.',
            'examples' => [['speaker' => '', 'text' => 'クッキーをください。', 'translation' => 'A cookie, please.']]];
    }

    private function corrected(): array
    {
        $this->mock(PracticeProvider::class)->shouldReceive('generate')->andReturnUsing(fn ($stage, $context) => match ($stage) {
            'topics' => PracticeFixture::topics(),
            'lesson' => $this->lesson($context['input']['action'] === 'another'),
            'review' => ['approved' => true, 'issues' => ''],
            'feedback' => $this->grade($context),
            'message' => ['message' => 'A polite request is needed.', 'examples' => []],
        });
        $initial = $this->prepare($this->source())->assertOk()->json('data');
        $selected = $this->turn($initial, 'select', ['topicIds' => ['point-1']])->assertOk()->json('data');
        $question = $this->turn($selected, 'ready')->assertOk()->json('data');

        return $this->turn($question, 'answer', ['text' => 'クッキー'])->assertOk()
            ->assertJsonPath('data.state.phase', 'feedback')->assertJsonCount(3, 'data.state.turns')
            ->assertJsonPath('data.state.turns.2.text', 'Add a request phrase.')->json('data');
    }

    public function test_saved_correction_accepts_a_revision_and_advances_once_without_another_action(): void
    {
        $this->mock(PracticeAnswerCheck::class)->shouldReceive('accepts')->once()->andReturnFalse();
        $original = $this->corrected();
        $saved = $this->getJson('/api/journal/practice/'.$original['id'])->assertOk()->json('data');
        $this->turn($saved, 'answer')->assertUnprocessable();
        $reply = ['text' => 'クッキーをください。', 'requestId' => (string) Str::uuid()];
        $result = $this->turn($saved, 'answer', $reply)->assertOk()->assertJsonPath('data.state.phase', 'exercise')
            ->assertJsonPath('data.state.turns.3.text', $reply['text'])->assertJsonPath('data.state.turns.4.kind', 'correct')
            ->assertJsonPath('data.state.turns.5.text', self::LABEL)->assertJsonCount(6, 'data.state.turns')
            ->assertJsonMissingPath('data.state.lesson.exercise.rubric')->json('data');
        $this->assertSame($original['state']['turns'], array_slice($result['state']['turns'], 0, 3));
        $this->turn($saved, 'answer', $reply)->assertOk()->assertJsonPath('data.version', $result['version'])->assertJsonCount(6, 'data.state.turns');
        $this->turn($saved, 'answer', ['text' => $reply['text']])->assertConflict();
    }

    public function test_retry_stays_on_the_cafe_task_until_an_alternative_is_accepted(): void
    {
        $this->mock(PracticeAnswerCheck::class)->shouldReceive('accepts')->times(3)
            ->with($this->lesson(false)['exercise'], \Mockery::type('string'))->andReturn(false, false, true);
        $session = $this->corrected();
        $prepared = PracticeSession::findOrFail($session['id'])->state['aheadId'];
        $retry = $this->turn($session, 'answer', ['text' => 'クッキーです。'])->assertOk()
            ->assertJsonPath('data.state.phase', 'feedback')->assertJsonPath('data.state.lesson.exercise.instruction', self::REQUEST)
            ->assertJsonCount(5, 'data.state.turns')->json('data');
        $this->assertSame($prepared, PracticeSession::findOrFail($session['id'])->state['aheadId']);
        $this->turn($retry, 'answer', ['text' => 'クッキーをおねがいします。'])->assertOk()
            ->assertJsonPath('data.state.turns.6.kind', 'correct')->assertJsonPath('data.state.turns.7.text', self::LABEL);
    }

    public function test_clarification_preserves_feedback_and_the_tutor_can_accept_a_revision_with_notes(): void
    {
        $this->mock(PracticeAnswerCheck::class)->shouldReceive('accepts')->once()->andReturnFalse();
        $session = $this->corrected();
        $clarified = $this->turn($session, 'message', ['text' => 'Why?'])->assertOk()
            ->assertJsonPath('data.state.phase', 'feedback')->assertJsonPath('data.state.turns.3.kind', 'clarify')->json('data');
        $this->turn($clarified, 'answer', ['text' => 'クッキーをおねがいします。'])->assertOk()
            ->assertJsonPath('data.state.turns.5.segments.0.text', 'クッキーをおねがいします。')
            ->assertJsonPath('data.state.turns.6.kind', 'correct')
            ->assertJsonPath('data.state.turns.6.reinforcement', 'That’s right.')
            ->assertJsonPath('data.state.turns.6.text', 'That’s right.')
            ->assertJsonPath('data.state.turns.7.text', self::LABEL)->assertJsonPath('data.state.phase', 'exercise');
    }

    public function test_revision_needs_room_for_the_answer_and_its_feedback(): void
    {
        $this->mock(PracticeAnswerCheck::class)->shouldReceive('accepts')->once()->andReturnFalse();
        $session = $this->corrected();
        $stored = PracticeSession::findOrFail($session['id']);
        $state = $stored->state;
        $state['turns'] = array_merge(array_fill(0, 156, $state['turns'][0]), $state['turns']);
        $stored->forceFill(['state' => $state])->save();

        $this->turn($session, 'answer', ['text' => 'クッキーをください。'])->assertUnprocessable();
        $this->assertSame($session['version'], $stored->refresh()->version);
        $this->turn($session, 'finish')->assertOk()->assertJsonPath('data.state.phase', 'complete');
    }
}
