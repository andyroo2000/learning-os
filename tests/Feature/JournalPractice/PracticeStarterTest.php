<?php

namespace Tests\Feature\JournalPractice;

use App\Domain\Journal\Models\JournalAnalysis;
use App\Domain\JournalPractice\Actions\PracticeCompletion;
use App\Domain\JournalPractice\Actions\ProcessPractice;
use App\Domain\JournalPractice\Models\PracticeOperation;
use App\Domain\JournalPractice\Models\PracticeSession;
use App\Domain\JournalPractice\Services\PracticeProvider;
use App\Domain\JournalPractice\Support\PracticeContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

class PracticeStarterTest extends PracticeTestCase
{
    private function nextAnalysis(JournalAnalysis $previous): JournalAnalysis
    {
        $new = $previous->replicate();
        $new->source_version++;
        $segments = $previous->result['segments'];
        $segments[] = $segments[0];
        $new->result = ['segments' => $segments];
        $new->source_body .= $segments[2]['text'];
        $new->save();

        return $new;
    }

    private function runStage(PracticeOperation $op): void
    {
        $op->refresh();
        app(ProcessPractice::class)->handle($op->id, $op->stage, $op->repairs, $op->attempt);
    }

    private function returning(): array
    {
        $source = $this->source();
        $this->provider();
        $previous = $this->prepare($source)->assertOk()->json('data');
        $this->turn($previous, 'select', ['topicIds' => ['point-1']])->assertOk();
        Queue::fake();
        $analysis = $this->nextAnalysis($source);
        $id = $this->prepare($analysis)->assertOk()->json('data.id');
        $saved = PracticeSession::findOrFail($id);
        $topic = PracticeFixture::topics()['topics'][0];
        $this->mock(PracticeProvider::class)->shouldReceive('generate')->andReturnUsing(fn ($stage, $context) => match ($stage) {
            'topics' => ['topics' => [$topic, [...$topic, 'title' => 'Another topic', 'sourceIndexes' => [2]]]],
            'lesson' => PracticeFixture::lesson(),
            'review' => ['approved' => true, 'issues' => ''],
        });
        $this->runStage(PracticeOperation::findOrFail($saved->pending_id));
        $slot = PracticeOperation::findOrFail($saved->refresh()->state['aheadId']);
        $public = $this->prepare($analysis)->assertOk()->assertJsonPath('data.busy', false)
            ->assertJsonMissingPath('data.state.aheadId')->assertJsonPath('data.state.lesson', null)->json('data');
        $this->assertSame('point-1', $slot->input['starterTopic']);
        $this->assertSame('point-1', PracticeContext::forOperation($slot)['topic']['id']);
        $this->assertSame(1, PracticeOperation::where('session_id', $id)->where('input->action', 'starter')->count());

        return [$saved, $slot, $public];
    }

    public function test_warming_topics_does_not_qualify_a_user_or_another_account(): void
    {
        $this->exercise();
        $source = $this->source(); // A different signed-in user.
        $this->provider();
        foreach ([$source, $this->nextAnalysis($source)] as $analysis) {
            $id = $this->prepare($analysis)->assertOk()->json('data.id');
            $this->assertArrayNotHasKey('aheadId', PracticeSession::findOrFail($id)->state);
        }
    }

    public function test_matching_reviewed_starter_is_published_once_and_refills_only_after_selection(): void
    {
        [$saved, $starter, $public] = $this->returning();
        $this->runStage($starter);
        $this->runStage($starter);
        $this->assertSame('done', $starter->fresh()->status);
        $this->assertNull($saved->refresh()->state['lesson']);
        $this->assertEquals($public['version'], $saved->version);
        $this->assertSame(2, PracticeOperation::where('session_id', $saved->id)->count());
        $request = ['requestId' => (string) Str::uuid(), 'topicIds' => ['point-1', 'point-2']];
        $opened = $this->turn($public, 'select', $request)->assertOk()->assertJsonPath('data.busy', false)
            ->assertJsonPath('data.state.phase', 'explanation')->assertJsonMissingPath('data.state.lesson.exercise.rubric')->json('data');
        $this->turn($public, 'select', $request)->assertOk()->assertJsonPath('data.version', $opened['version']);
        $this->assertSame('another', PracticeOperation::findOrFail($saved->refresh()->state['aheadId'])->input['action']);
        $this->assertSame(4, PracticeOperation::where('session_id', $saved->id)->count());
    }

    public function test_expired_unpublished_starter_does_not_make_a_new_selection_wait_on_a_lost_job(): void
    {
        [$saved, $starter, $public] = $this->returning();
        $starter->forceFill(['updated_at' => now()->subMinutes(4)])->save();
        $this->turn($public, 'select', ['topicIds' => ['point-1']])->assertOk()->assertJsonPath('data.busy', true)
            ->assertJsonPath('data.error', null);
        $this->assertSame('failed', $starter->fresh()->status);
        $this->assertNotSame($starter->id, $saved->refresh()->pending_id);
        $this->assertSame('select', PracticeOperation::findOrFail($saved->pending_id)->input['action']);
    }

    public function test_select_joins_same_starter_during_quality_review(): void
    {
        [$saved, $starter, $public] = $this->returning();
        $this->runStage($starter);
        $this->turn($public, 'select', ['topicIds' => ['point-1']])->assertOk()
            ->assertJsonPath('data.busy', true)->assertJsonPath('data.state.lesson', null);
        $this->assertSame($starter->id, $saved->refresh()->pending_id);
        $this->runStage($starter);
        $this->assertNull($saved->refresh()->pending_id);
        $this->assertSame('explanation', $saved->state['phase']);
    }

    public function test_different_first_selection_discards_running_review_and_ignores_its_late_repair_request(): void
    {
        [$saved, $starter, $public] = $this->returning();
        $this->runStage($starter);
        $starter->refresh()->forceFill(['status' => 'running'])->save();
        $this->turn($public, 'select', ['topicIds' => ['point-2', 'point-1']])->assertOk()
            ->assertJsonPath('data.busy', true)->assertJsonPath('data.state.lesson', null);
        $this->assertSame('cancelled', $starter->fresh()->status);
        $next = app(PracticeCompletion::class)->handle($starter, ['approved' => false, 'issues' => 'Late review.']);
        $this->assertNull($next);
        $wanted = PracticeOperation::findOrFail($saved->fresh()->pending_id);
        $this->assertSame('select', $wanted->input['action']);
        $this->assertSame('point-2', $wanted->input['topicIds'][0]);
    }
}
