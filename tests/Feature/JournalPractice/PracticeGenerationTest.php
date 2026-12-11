<?php

namespace Tests\Feature\JournalPractice;

use App\Domain\JournalPractice\Actions\PracticeDispatch;
use App\Domain\JournalPractice\Models\PracticeOperation;
use App\Domain\JournalPractice\Services\PracticeProvider;
use App\Jobs\GenerateJournalPractice;
use Illuminate\Support\Facades\Queue;

class PracticeGenerationTest extends PracticeTestCase
{
    public function test_unreviewed_or_rejected_lessons_are_never_displayed(): void
    {
        $source = $this->source();
        $provider = $this->mock(PracticeProvider::class);
        $provider->shouldReceive('generate')->with('topics', \Mockery::any())->once()->andReturn(PracticeFixture::topics());
        $provider->shouldReceive('generate')->with('lesson', \Mockery::any())->twice()->andReturn(PracticeFixture::lesson());
        $provider->shouldReceive('generate')->with('review', \Mockery::any())->twice()->andReturn(['approved' => false, 'issues' => 'Ambiguous task.']);
        $session = $this->prepare($source)->assertOk()->json('data');
        $result = $this->turn($session, 'select', ['topicIds' => ['point-1']])->assertOk()->json('data');
        $this->assertNull($result['state']['lesson']);
        $this->assertNotEmpty($result['error']);
        $this->assertFalse($result['busy']);
    }

    public function test_reviewer_can_request_one_repair_before_approval(): void
    {
        $source = $this->source();
        $provider = $this->mock(PracticeProvider::class);
        $provider->shouldReceive('generate')->with('topics', \Mockery::any())->andReturn(PracticeFixture::topics());
        $provider->shouldReceive('generate')->with('lesson', \Mockery::any())->times(3)->andReturn(PracticeFixture::lesson());
        $provider->shouldReceive('generate')->with('review', \Mockery::any())->times(3)->andReturn(
            ['approved' => false, 'issues' => 'Clarify the context.'], ['approved' => true, 'issues' => '']);
        $session = $this->prepare($source)->assertOk()->json('data');
        $this->turn($session, 'select', ['topicIds' => ['point-1']])->assertOk()->assertJsonPath('data.state.phase', 'explanation');
    }

    public function test_failed_answer_keeps_original_text_and_explicit_retry_finishes_once(): void
    {
        $session = $this->exercise();
        $this->mock(PracticeProvider::class)->shouldReceive('generate')->once()->andThrow(new \RuntimeException('Offline'));
        $failed = $this->turn($session, 'answer', ['text' => "おもしろかったですよ。\n"])->assertOk()->json('data');
        $this->assertSame("おもしろかったですよ。\n", $failed['pendingText']);
        $this->assertSame('exercise', $failed['state']['phase']);
        $this->assertCount(1, $failed['state']['turns']);
        $operation = PracticeOperation::where('session_id', $session['id'])->where('status', 'failed')->sole();
        $this->provider();
        $this->postJson('/api/journal/practice/'.$session['id'].'/retry')->assertOk()->assertJsonCount(3, 'data.state.turns')->assertJsonPath('data.error', null);
        PracticeDispatch::fail($operation->id, $operation->stage, $operation->repairs, $operation->attempt);
        $this->assertSame('done', $operation->fresh()->status);
    }

    public function test_duplicate_queue_delivery_and_stale_failure_hook_cannot_change_a_finished_session(): void
    {
        Queue::fake();
        $source = $this->source();
        $this->provider();
        $session = $this->prepare($source)->assertOk()->assertJsonPath('data.busy', true)->json('data');
        $operation = PracticeOperation::where('session_id', $session['id'])->sole();
        $job = new GenerateJournalPractice($operation->id, 'topics', 0, 1);
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        $job->failed(new \RuntimeException('Late failure'));
        $this->getJson('/api/journal/practice/'.$session['id'])->assertOk()->assertJsonPath('data.state.topicsReady', true)->assertJsonPath('data.version', 2)->assertJsonPath('data.error', null);
    }

    public function test_enqueue_failure_is_recoverable_instead_of_leaving_permanent_loading(): void
    {
        $source = $this->source();
        Queue::shouldReceive('connection')->andThrow(new \RuntimeException('Queue offline'));
        $result = $this->prepare($source)->assertOk()->json('data');
        $this->assertFalse($result['busy']);
        $this->assertNotEmpty($result['error']);
    }
}
