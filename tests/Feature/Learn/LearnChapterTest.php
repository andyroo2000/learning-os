<?php

namespace Tests\Feature\Learn;

use App\Domain\Learn\Models\LearnSession;
use App\Domain\Learn\Services\GenerateLearnFeedback;
use App\Domain\Learn\Support\LearnCatalog;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

class LearnChapterTest extends LearnFeatureTestCase
{
    private function turn(array $session, string $action, ?string $text = null): TestResponse
    {
        return $this->postJson('/api/learn/sessions/'.$session['id'].'/turn', [
            'action' => $action, 'text' => $text, 'expectedVersion' => $session['version'], 'requestId' => (string) Str::uuid(),
        ]);
    }

    private function open(string $id): array
    {
        return $this->postJson('/api/learn/lessons/'.$id.'/session')->assertOk()->json('data');
    }

    public function test_previous_keeps_feedback_review_identity_and_bookmarks_without_tutor_calls(): void
    {
        $this->signIn();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->mock(GenerateLearnFeedback::class)->shouldNotReceive('handle');
        $session = $this->open('quartet-1-toori');
        $this->turn($session, 'previous')->assertUnprocessable();
        $turns = [['id' => 'clarification', 'stepKey' => 'review:2:0', 'kind' => 'clarify',
            'text' => 'Why?', 'message' => 'Saved explanation', 'segments' => []]];
        LearnSession::findOrFail($session['id'])->forceFill(['state' => [
            'phase' => 'check', 'index' => 1, 'answered' => false, 'reviewing' => true, 'reviewRun' => 2, 'turns' => $turns,
        ]])->save();
        $prior = $session;
        $session = $this->turn($session, 'previous')->assertOk()
            ->assertJsonPath('data.state.index', 0)->assertJsonPath('data.state.reviewRun', 2)
            ->assertJsonPath('data.prompt.id', 'connection')->json('data');
        $this->assertSame($turns, $session['state']['turns']);
        $this->turn($prior, 'previous')->assertConflict();
        $session = $this->turn($session, 'next')->assertOk()->assertJsonPath('data.state.index', 1)->json('data');
        $session = $this->turn($session, 'previous')->assertOk()->json('data');
        $session = $this->turn($session, 'workbook')->assertOk()->json('data');
        $this->turn($session, 'previous')->assertUnprocessable();
        $session = $this->turn($session, 'understand')->assertOk()->assertJsonPath('data.state.index', 0)->json('data');
        $this->assertSame($turns, $session['state']['turns']);
    }

    public function test_explanation_only_points_finish_without_empty_workbook_states(): void
    {
        $this->signIn();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->mock(GenerateLearnFeedback::class)->shouldNotReceive('handle');
        foreach (['quartet-1-toieba', 'quartet-1-kikkake'] as $id) {
            $session = $this->open($id);
            $this->turn($session, 'workbook')->assertUnprocessable();
            $this->turn($session, 'ready')->assertUnprocessable();
            $this->turn($session, 'reflect')->assertUnprocessable();
            foreach (app(LearnCatalog::class)->find($id)['checks'] as $step) {
                $this->assertSame($step['id'], $session['prompt']['id']);
                $session = $this->turn($session, 'next')->assertOk()->json('data');
            }
            $this->assertSame('complete', $session['state']['phase']);
            $this->assertTrue($session['state']['completed']);
            $session = $this->turn($session, 'review')->assertOk()->assertJsonPath('data.state.index', 0)->json('data');
            $this->turn($session, 'reflect')->assertOk()->assertJsonPath('data.state.phase', 'complete');
        }
    }

    public function test_every_chapter_lesson_runs_through_its_exact_dedicated_workbook_set(): void
    {
        $this->signIn();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->mock(GenerateLearnFeedback::class)->shouldReceive('handle')->times(42)->andReturn([
            'message' => 'Test feedback.', 'segments' => [],
        ]);
        $lessons = app(LearnCatalog::class)->all();
        $this->assertSame(['quartet-1-toieba', 'quartet-1-nara', 'quartet-1-toori', 'quartet-1-rashii',
            'quartet-1-tameni', 'quartet-1-kikkake', 'quartet-1-youninaru', 'quartet-1-younisuru', 'quartet-1-niyoruto'], array_column($lessons, 'id'));
        $this->assertSame([0, 7, 6, 6, 6, 0, 6, 6, 5], array_map(fn ($lesson) => count($lesson['exercises']), $lessons));
        foreach ($lessons as $lesson) {
            $this->completeLesson($lesson);
        }
    }

    public function test_guided_practice_preserves_the_workbook_bookmark_and_skips_answered_tasks_when_backtracking(): void
    {
        $this->signIn();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->mock(GenerateLearnFeedback::class)->shouldReceive('handle')->twice()
            ->andReturn(['message' => 'Feedback.', 'segments' => []]);

        $session = $this->open('quartet-1-toori');
        $session = $this->turn($session, 'workbook')->assertOk()->assertJsonPath('data.prompt.id', 'fuji')->json('data');
        $session = $this->turn($session, 'answer', 'First attempt')->assertOk()->json('data');
        $session = $this->advance($session);
        $this->assertSame('plan', $session['prompt']['id']);
        $session = $this->turn($session, 'understand')->assertOk()->assertJsonPath('data.stepIndex', 0)->json('data');
        $session = $this->advance($session);
        $this->assertSame('cooking', $session['prompt']['id']);
        $session = $this->turn($session, 'workbook')->assertOk()->assertJsonMissingPath('data.stepIndex')
            ->assertJsonPath('data.prompt.id', 'plan')->json('data');
        $session = $this->turn($session, 'understand')->assertOk()->json('data');
        $session = $this->advance($session);
        $session = $this->turn($session, 'understand')->assertOk()
            ->assertJsonPath('data.prompt.id', 'connection')->assertJsonPath('data.nextStep.prompt.id', 'cooking')->json('data');
        $session = $this->practice($this->advance($session), 1);
        $this->assertSame('matching', $session['prompt']['id']);
        $session = $this->turn($session, 'previous')->assertOk()->assertJsonPath('data.stepIndex', 0)->json('data');
        $session = $this->advance($session);
        $this->assertSame(2, $session['stepIndex']);
        $this->assertSame('matching', $session['prompt']['id']);
        $this->assertSame(['exercise:0', 'exercise:4'], array_column($session['state']['turns'], 'stepKey'));
    }

    public function test_workbook_shortcut_after_guided_practice_still_requires_every_unanswered_exercise(): void
    {
        $this->signIn();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->mock(GenerateLearnFeedback::class)->shouldReceive('handle')->times(6)
            ->andReturn(['message' => 'Feedback.', 'segments' => []]);
        $session = $this->practice($this->advance($this->open('quartet-1-toori')), 1);
        $session = $this->turn($session, 'workbook')->assertOk()->json('data');
        foreach (['fuji', 'plan', 'teacher', 'party', 'cooking', 'test'] as $id) {
            $this->assertArrayNotHasKey('stepIndex', $session);
            $this->assertSame($id, $session['prompt']['id']);
            $this->assertSame($id === 'cooking', $session['state']['answered']);
            if (! $session['state']['answered']) {
                $this->turn($session, 'next')->assertUnprocessable();
                $session = $this->turn($session, 'answer', 'An attempt.')->assertOk()->json('data');
            }
            $session = $this->advance($session);
        }
        $this->assertSame('complete', $session['state']['phase']);
        $this->assertSame(['exercise:4', 'exercise:0', 'exercise:1', 'exercise:2', 'exercise:3', 'exercise:5'],
            array_column($session['state']['turns'], 'stepKey'));
    }

    public function test_resuming_the_last_explanation_catches_up_on_only_unanswered_practice_before_finishing(): void
    {
        $this->signIn();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->mock(GenerateLearnFeedback::class)->shouldReceive('handle')->times(5)
            ->andReturn(['message' => 'Feedback.', 'segments' => []]);
        $session = $this->open('quartet-1-toori');
        $saved = [
            ['id' => 'first', 'kind' => 'answer', 'stepKey' => 'exercise:0'],
            ['id' => 'revised', 'kind' => 'answer', 'stepKey' => 'exercise:0'],
            ['id' => 'question', 'kind' => 'clarify', 'stepKey' => 'exercise:2'],
        ];
        LearnSession::findOrFail($session['id'])->forceFill(['state' => [
            'phase' => 'check', 'index' => 4, 'answered' => false, 'turns' => $saved,
        ]])->save();
        $session = $this->open('quartet-1-toori');
        $this->assertSame('noun-plan', $session['prompt']['id']);
        $this->assertSame(5, $session['stepIndex']);
        $session = $this->advance($session);
        foreach (['plan', 'test', 'cooking', 'party', 'teacher'] as $index => $id) {
            $this->assertSame($id, $session['prompt']['id']);
            $session = $this->practice($session, 6 + $index);
        }
        $this->assertSame('complete', $session['state']['phase']);
        $this->assertSame(10, $session['stepIndex']);
        $this->assertSame($saved, array_slice($session['state']['turns'], 0, count($saved)));
    }

    private function completeLesson(array $lesson): void
    {
        $session = $this->open($lesson['id']);
        $exercises = array_column($lesson['exercises'], null, 'id');
        $practice = $lesson['practiceAfter'] ?? [];
        $this->assertEqualsCanonicalizing(array_keys($exercises), array_merge(...array_values($practice)));
        if ($exercises) {
            $this->assertNotEmpty($practice[$lesson['checks'][0]['id']]);
        }
        $position = 0;
        foreach ($lesson['checks'] as $index => $step) {
            $this->assertSame($step['id'], $session['prompt']['id']);
            $this->assertSame('Does that make sense so far?', $step['prompt']);
            $this->assertSame($index, $session['state']['index']);
            $this->assertSame($exercises ? $position : null, $session['stepIndex'] ?? null);
            $session = $this->advance($session);
            $position++;
            foreach ($practice[$step['id']] ?? [] as $id) {
                $this->assertSame($exercises[$id], $session['prompt']);
                $this->assertSame(array_search($id, array_keys($exercises), true), $session['state']['index']);
                $session = $this->practice($session, $position++);
            }
        }
        $this->assertSame('complete', $session['state']['phase']);
        $this->assertTrue($session['state']['completed']);
        $this->assertNull($session['nextStep']);
        $this->assertSame($exercises ? $position - 1 : null, $session['stepIndex'] ?? null);
        $this->assertCount(count($exercises), $session['state']['turns']);
    }

    private function practice(array $session, int $position): array
    {
        $this->assertSame('exercise', $session['state']['phase']);
        $this->assertFalse($session['state']['answered']);
        $this->assertNull($session['nextStep']);
        $this->assertSame($position, $session['stepIndex']);
        $this->turn($session, 'next')->assertUnprocessable();
        $answered = $this->turn($session, 'answer', 'An attempted completion.')->assertOk()
            ->assertJsonPath('data.state.answered', true)->assertJsonPath('data.stepIndex', $position)->json('data');
        $turns = $answered['state']['turns'];
        $this->assertSame('exercise:'.$session['state']['index'], $turns[array_key_last($turns)]['stepKey']);

        return $this->advance($answered);
    }

    private function advance(array $session): array
    {
        $preview = $session['nextStep'];
        $next = $this->turn($session, 'next')->assertOk()->json('data');
        $this->assertSame($preview['phase'], $next['state']['phase']);
        $this->assertSame($preview['index'], $next['state']['index']);
        $this->assertSame($preview['prompt'], $next['prompt']);
        $this->assertSame($preview['stepIndex'] ?? null, $next['stepIndex'] ?? null);

        return $next;
    }
}
