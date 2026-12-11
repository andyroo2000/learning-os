<?php

namespace Tests\Feature\JournalPractice;

use App\Domain\JournalPractice\Actions\ProcessPractice;
use App\Domain\JournalPractice\Models\PracticeOperation;
use App\Domain\JournalPractice\Models\PracticeSession;
use App\Domain\JournalPractice\Services\PracticeAnswerCheck;
use App\Domain\JournalPractice\Services\PracticeProvider;
use App\Domain\JournalPractice\Support\ReviewedAnswer;
use App\Jobs\GenerateJournalPractice;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

class PracticeLookaheadTest extends PracticeTestCase
{
    private function start(): array
    {
        $source = $this->source();
        $this->provider();
        $session = $this->prepare($source)->assertOk()->json('data');
        Queue::fake();
        $selected = $this->turn($session, 'select', ['topicIds' => ['point-1']])->assertOk()->json('data');
        $first = PracticeOperation::findOrFail(PracticeSession::findOrFail($selected['id'])->pending_id);
        $this->runStage($first);
        Queue::fake(); // Count only the follow-up dispatches.
        $this->runStage($first);
        $url = '/api/journal/practice/'.$selected['id'];
        $opened = $this->getJson($url)->assertOk()->assertJsonPath('data.state.phase', 'explanation')->json('data');
        $ahead = $this->slot($opened)->id;
        $session = $this->turn($opened, 'ready')->assertOk()->assertJsonPath('data.busy', false)->json('data');
        $this->assertSame($ahead, $this->slot($session)->id);

        return $session;
    }

    private function slot(array $session): PracticeOperation
    {
        return PracticeOperation::findOrFail(PracticeSession::findOrFail($session['id'])->state['aheadId']);
    }

    private function runStage(PracticeOperation $operation): void
    {
        $operation->refresh();
        app(ProcessPractice::class)->handle($operation->id, $operation->stage, $operation->repairs, $operation->attempt);
    }

    public function test_only_one_reviewed_question_is_buffered_without_blocking_or_invalidating_the_current_version(): void
    {
        $session = $this->start();
        $slot = $this->slot($session);
        $this->mock(PracticeAnswerCheck::class)->shouldNotReceive('accepts');
        $lesson = PracticeFixture::lesson();
        $lesson['exercise']['instruction'] = 'Describe yesterday’s dinner.';
        $lesson['exercise']['rubric']['modelAnswer'] = 'おいしかったです。';
        $lesson['exercise']['rubric']['reinforcement'] = 'です keeps the reply polite.';
        $provider = $this->mock(PracticeProvider::class);
        $provider->shouldReceive('generate')->once()->with('lesson', \Mockery::any())->andReturn($lesson);
        $provider->shouldReceive('generate')->once()->with('review', \Mockery::any())->andReturn(['approved' => true, 'issues' => '']);
        $this->runStage($slot);
        $this->runStage($slot);
        $this->getJson('/api/journal/practice/'.$session['id'])->assertOk()->assertJsonPath('data.version', $session['version'])
            ->assertJsonMissingPath('data.state.aheadId')->assertJsonMissing(['instruction' => $lesson['exercise']['instruction']])
            ->assertJsonMissingPath('data.state.lesson.exercise.rubric')->assertJsonMissing(['reinforcement' => 'かった shows past tense.']);
        $result = $this->turn($session, 'answer', ['text' => '　おもしろかったです　'])->assertOk()
            ->assertJsonPath('data.busy', false)->assertJsonPath('data.state.turns.2.text', 'いいですね！')
            ->assertJsonPath('data.state.turns.2.reinforcement', 'かった shows past tense.')
            ->assertJsonMissing(['reinforcement' => 'です keeps the reply polite.'])
            ->assertJsonPath('data.state.turns.3.text', $lesson['exercise']['instruction'])->assertJsonMissingPath('data.state.lesson.exercise.rubric')->json('data');
        $this->assertNotEquals($slot->id, $this->slot($result)->id);
        Queue::assertPushed(GenerateJournalPractice::class, 3); // lesson, its review, one refill
        $this->turn($result, 'next')->assertOk()->assertJsonPath('data.state.phase', 'complete');
    }

    public function test_answer_arriving_during_review_promotes_the_same_job_and_shows_confirmation_immediately(): void
    {
        $session = $this->start();
        $slot = $this->slot($session);
        $this->runStage($slot);
        $waiting = $this->turn($session, 'answer', ['text' => 'おもしろかったです'])->assertOk()->assertJsonPath('data.busy', true)
            ->assertJsonPath('data.state.turns.2.kind', 'correct')->assertJsonCount(3, 'data.state.turns')->json('data');
        $this->assertSame($slot->id, PracticeSession::findOrFail($session['id'])->pending_id);
        $this->runStage($slot);
        $this->getJson('/api/journal/practice/'.$session['id'])->assertOk()->assertJsonPath('data.busy', false)
            ->assertJsonPath('data.version', $waiting['version'] + 1)->assertJsonCount(4, 'data.state.turns');
    }

    private function finishGrading(array $session, string $answer): array
    {
        $this->turn($session, 'answer', ['text' => $answer])->assertOk()->assertJsonPath('data.busy', true);
        $saved = PracticeSession::findOrFail($session['id']);
        $feedback = PracticeOperation::findOrFail($saved->pending_id);
        $this->assertSame('feedback', $feedback->stage);
        $this->runStage($feedback);

        return $this->getJson('/api/journal/practice/'.$session['id'])->assertOk()->assertJsonPath('data.busy', false)
            ->assertJsonPath('data.state.phase', 'feedback')->assertJsonPath('data.state.turns.1.text', $answer)->json('data');
    }

    public static function tutorGrades(): array
    {
        return ['tutor accepts a different answer' => [true], 'tutor corrects an answer' => [false]];
    }

    #[DataProvider('tutorGrades')]
    public function test_another_example_after_grading_immediately_reuses_the_reviewed_question(bool $correct): void
    {
        $session = $this->start();
        $this->mock(PracticeAnswerCheck::class)->shouldReceive('accepts')->once()->andReturn(false);
        $slot = $this->slot($session);
        $lesson = PracticeFixture::lesson();
        $lesson['exercise']['instruction'] = 'Tell me about a different film.';
        $answer = $correct ? 'とてもおもしろかったです。' : 'そこへへ';
        $feedback = PracticeFixture::feedback($answer);
        $feedback['correct'] = $correct;
        if (! $correct) {
            $feedback['message'] = 'Use the particle once.';
            $feedback['segments'][0]['reading'] = 'そこへ';
            $feedback['segments'][] = ['reading' => 'へ', 'kind' => 'correction', 'suggestionReading' => '',
                'replacementReading' => '', 'explanationReading' => 'The particle is repeated.'];
        }
        $provider = $this->mock(PracticeProvider::class);
        $provider->shouldReceive('generate')->once()->with('lesson', \Mockery::any())->andReturn($lesson);
        $provider->shouldReceive('generate')->once()->with('review', \Mockery::any())->andReturn(['approved' => true, 'issues' => '']);
        $provider->shouldReceive('generate')->once()->with('feedback', \Mockery::any())->andReturn($feedback);
        $this->runStage($slot);
        $this->runStage($slot);
        $graded = $this->finishGrading($session, $answer);
        $this->assertSame($slot->id, $this->slot($graded)->id);
        $request = ['requestId' => (string) Str::uuid()];
        $next = $this->turn($graded, 'another', $request)->assertOk()->assertJsonPath('data.busy', false)
            ->assertJsonPath('data.state.turns.2.text', $feedback['message'])
            ->assertJsonMissingPath('data.state.turns.2.reinforcement')
            ->assertJsonPath('data.state.turns.3.text', $lesson['exercise']['instruction'])->json('data');
        $this->turn($graded, 'another', $request)->assertOk()->assertJsonPath('data.version', $next['version'])->assertJsonCount(4, 'data.state.turns');
        $this->assertNotSame($slot->id, $this->slot($next)->id);
        Queue::assertPushed(GenerateJournalPractice::class, 4); // original exercise + review, grading, one refill
    }

    public function test_another_example_after_feedback_adopts_a_review_in_progress(): void
    {
        $session = $this->start();
        $slot = $this->slot($session);
        $this->runStage($slot);
        $graded = $this->finishGrading($session, 'おもしろくなかったです。');
        $this->turn($graded, 'another')->assertOk()->assertJsonPath('data.busy', true)->assertJsonCount(3, 'data.state.turns');
        $this->assertSame($slot->id, PracticeSession::findOrFail($session['id'])->pending_id);
        $this->runStage($slot);
        $this->getJson('/api/journal/practice/'.$session['id'])->assertOk()->assertJsonCount(4, 'data.state.turns')->assertJsonPath('data.busy', false);
        Queue::assertPushed(GenerateJournalPractice::class, 4);
    }

    public function test_lookahead_finishing_during_grading_leaves_the_tutors_feedback_pending(): void
    {
        $session = $this->start();
        $slot = $this->slot($session);
        $this->runStage($slot);
        $this->turn($session, 'answer', ['text' => 'たのしかったです。'])->assertOk()->assertJsonPath('data.busy', true);
        $this->runStage($slot);
        $saved = PracticeSession::findOrFail($session['id']);
        $this->assertSame('done', $slot->fresh()->status);
        $this->assertSame($slot->id, $saved->state['aheadId']);
        $this->assertSame('feedback', PracticeOperation::findOrFail($saved->pending_id)->stage);
        $this->assertCount(1, $saved->state['turns']);
    }

    public function test_legacy_feedback_without_a_prepared_question_starts_one_after_grading(): void
    {
        $session = $this->start();
        $saved = PracticeSession::findOrFail($session['id']);
        $state = $saved->state;
        unset($state['aheadId']);
        $saved->forceFill(['state' => $state])->save();
        $graded = $this->finishGrading($session, 'たのしかったです。');
        $this->assertSame('queued', $this->slot($graded)->status);
        $state = $saved->refresh()->state;
        $state['turns'] = array_fill(0, 159, $state['turns'][0]);
        $saved->forceFill(['state' => $state])->save();
        $this->turn($graded, 'another')->assertUnprocessable();
        $this->turn($graded, 'finish')->assertOk()->assertJsonPath('data.state.phase', 'complete');
    }

    public function test_lightweight_acceptance_presents_the_prepared_question_once_with_the_original_answer(): void
    {
        $session = $this->start();
        $slot = $this->slot($session);
        $this->runStage($slot);
        $this->runStage($slot);
        $answer = 'とても面白かったです。';
        $this->mock(PracticeAnswerCheck::class)->shouldReceive('accepts')->once()->with(\Mockery::type('array'), $answer)->andReturn(true);
        $this->mock(PracticeProvider::class)->shouldNotReceive('generate');
        $request = ['text' => $answer, 'requestId' => (string) Str::uuid()];
        $result = $this->turn($session, 'answer', $request)->assertOk()->assertJsonPath('data.busy', false)
            ->assertJsonPath('data.state.turns.1.text', $answer)->assertJsonPath('data.state.turns.2.kind', 'correct')
            ->assertJsonPath('data.state.turns.2.text', 'いいですね！')->assertJsonMissingPath('data.state.turns.2.reinforcement')
            ->assertJsonPath('data.state.turns.3.kind', 'question')->assertJsonCount(4, 'data.state.turns')->json('data');
        $this->turn($session, 'answer', $request)->assertOk()->assertJsonPath('data.version', $result['version']);
        $this->assertNotSame($slot->id, $this->slot($session)->id);
    }

    public function test_failed_inline_grade_can_retry_and_queue_feedback_for_the_same_answer(): void
    {
        $session = $this->start();
        $answer = 'たのしかったです。';
        $checker = $this->mock(PracticeAnswerCheck::class);
        $checker->shouldReceive('accepts')->once()->ordered()->andThrow(new \RuntimeException('Grader interrupted'));
        $checker->shouldReceive('accepts')->once()->ordered()->andReturn(false);
        $this->turn($session, 'answer', ['text' => $answer])->assertOk()
            ->assertJsonPath('data.busy', false)->assertJsonPath('data.pendingText', $answer)
            ->assertJsonPath('data.error', 'The tutor could not finish. Your progress is saved. Please retry.');
        $pending = PracticeSession::findOrFail($session['id'])->pending_id;
        $this->assertSame('failed', PracticeOperation::findOrFail($pending)->status);

        $this->postJson('/api/journal/practice/'.$session['id'].'/retry')->assertOk()
            ->assertJsonPath('data.busy', true)->assertJsonPath('data.error', null);
        $op = PracticeOperation::findOrFail($pending);
        $this->assertSame(['queued', 'feedback', 2], [$op->status, $op->stage, $op->attempt]);
        Queue::assertPushed(GenerateJournalPractice::class, 2); // lookahead and one tutor grade
    }

    public function test_a_late_acceptance_cannot_publish_into_a_retried_turn(): void
    {
        $session = $this->start();
        $saved = PracticeSession::findOrFail($session['id']);
        $this->mock(PracticeAnswerCheck::class)->shouldReceive('accepts')->once()->andReturnUsing(function () use ($saved) {
            $saved->refresh();
            PracticeOperation::whereKey($saved->pending_id)->update(['status' => 'queued', 'attempt' => 2]);

            return true;
        });
        $this->turn($session, 'answer', ['text' => 'とてもおもしろかったです。'])->assertOk()->assertJsonPath('data.busy', true);
        $this->assertSame('queued', PracticeOperation::findOrFail($saved->pending_id)->status);
        $this->assertSame($saved->version, $saved->fresh()->version);
        $this->assertSame($saved->state, $saved->fresh()->state);
        $this->assertSame($saved->pending_id, $saved->fresh()->pending_id);
    }

    public function test_reply_after_a_clarification_is_graded_with_the_conversation(): void
    {
        $this->mock(PracticeAnswerCheck::class)->shouldNotReceive('accepts');
        $session = $this->exercise();
        $clarified = $this->turn($session, 'message', ['text' => 'Could you explain that?'])->assertOk()->json('data');
        $this->turn($clarified, 'answer', ['text' => 'とてもおもしろかったです。'])->assertOk()
            ->assertJsonPath('data.state.phase', 'feedback')->assertJsonPath('data.state.turns.4.kind', 'feedback');
    }

    public function test_lightweight_acceptance_at_transcript_limit_clears_the_pending_turn(): void
    {
        $session = $this->start();
        $saved = PracticeSession::findOrFail($session['id']);
        $state = $saved->state;
        $state['turns'] = array_fill(0, 157, $state['turns'][0]);
        $saved->forceFill(['state' => $state])->save();
        $this->mock(PracticeAnswerCheck::class)->shouldReceive('accepts')->once()->andReturn(true);
        $this->turn($session, 'answer', ['text' => 'とても面白かったです。'])->assertOk();
        $this->assertNull($saved->refresh()->pending_id);
        $this->assertSame('correct', $saved->state['turns'][158]['kind']);
        $this->assertArrayNotHasKey('aheadId', $saved->state);
    }

    public function test_failed_lookahead_is_replaced_once_and_the_saved_match_stays_visible(): void
    {
        $session = $this->start();
        $old = $this->slot($session);
        $old->forceFill(['status' => 'failed'])->save();
        $this->turn($session, 'answer', ['text' => 'おもしろかったです'])->assertOk()
            ->assertJsonPath('data.state.turns.2.kind', 'correct')->assertJsonPath('data.busy', true);
        $pending = PracticeSession::findOrFail($session['id'])->pending_id;
        $this->assertNotSame($old->id, $pending);
        $this->assertSame('queued', PracticeOperation::findOrFail($pending)->status);
        Queue::assertPushed(GenerateJournalPractice::class, 2);
    }

    public function test_finish_cancels_the_slot_and_late_delivery_cannot_reopen_the_session(): void
    {
        $session = $this->start();
        $slot = $this->slot($session);
        $this->turn($session, 'finish')->assertOk()->assertJsonPath('data.state.phase', 'complete');
        $this->runStage($slot);
        $this->assertSame('cancelled', $slot->fresh()->status);
        Queue::assertPushed(GenerateJournalPractice::class, 1);
    }

    public function test_last_permitted_answer_is_acknowledged_without_preparing_an_unanswerable_question(): void
    {
        $session = $this->start();
        $saved = PracticeSession::findOrFail($session['id']);
        $state = $saved->state;
        $state['turns'] = array_fill(0, 157, $state['turns'][0]);
        $saved->forceFill(['state' => $state])->save();
        $this->turn($session, 'answer', ['text' => 'おもしろかったです'])->assertOk()
            ->assertJsonPath('data.state.phase', 'feedback')->assertJsonPath('data.state.turns.158.kind', 'correct');
        Queue::assertPushed(GenerateJournalPractice::class, 1);
    }

    public function test_only_surface_forms_and_reviewed_variants_match(): void
    {
        $exercise = ['rubric' => ['modelAnswer' => '映画[えいが]を見[み]られなかった。', 'alternatives' => ['映画が見られなかった。']]];
        $this->assertTrue(ReviewedAnswer::matches($exercise, '映画を見られなかった'));
        $this->assertTrue(ReviewedAnswer::matches($exercise, '映画が見られなかった。'));
        $this->assertFalse(ReviewedAnswer::matches($exercise, '映画を見なかった。'));
        $this->assertFalse(ReviewedAnswer::matches($exercise, '映画を見られなかった？'));
    }
}
