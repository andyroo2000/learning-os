<?php

namespace Tests\Feature\JournalPractice;

use App\Domain\JournalPractice\Actions\PracticeDispatch;
use App\Domain\JournalPractice\Actions\ProcessPractice;
use App\Domain\JournalPractice\Models\PracticeOperation;
use App\Domain\JournalPractice\Services\PracticeProvider;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

class PracticeRecoveryTest extends PracticeTestCase
{
    public function test_lost_dispatch_can_be_retried_without_late_job_overwriting_it(): void
    {
        Queue::fake();
        $source = $this->source();
        $session = $this->prepare($source)->assertOk()->json('data');
        $operation = PracticeOperation::where('session_id', $session['id'])->sole();
        $this->travel(4)->minutes();
        $this->getJson('/api/journal/practice/'.$session['id'])->assertOk()
            ->assertJsonPath('data.busy', false)->assertJsonPath('data.state.topicsReady', false);
        $this->postJson('/api/journal/practice/'.$session['id'].'/retry')->assertOk()->assertJsonPath('data.busy', true);
        PracticeDispatch::fail($operation->id, 'topics', 0, 1);
        $this->assertSame('queued', $operation->fresh()->status);
        $this->assertSame(2, $operation->fresh()->attempt);
    }

    public function test_retry_itself_recovers_stale_running_work_without_a_preceding_get(): void
    {
        Queue::fake();
        $session = $this->prepare($this->source())->assertOk()->json('data');
        $operation = PracticeOperation::where('session_id', $session['id'])->sole();
        $operation->forceFill(['status' => 'running'])->save();
        $this->travel(4)->minutes();
        $this->postJson('/api/journal/practice/'.$session['id'].'/retry')->assertOk()->assertJsonPath('data.busy', true);
        $this->assertSame('queued', $operation->fresh()->status);
        $this->assertSame(2, $operation->fresh()->attempt);
    }

    public function test_deleting_the_conversation_erases_practice_and_late_work_is_harmless(): void
    {
        Queue::fake();
        Storage::fake('local');
        $session = $this->prepare($this->source())->assertOk()->json('data');
        $operation = PracticeOperation::where('session_id', $session['id'])->sole();
        $entry = $operation->session->entry;
        $url = '/api/journal/entries/'.$entry->id;
        $preview = $this->getJson($url.'/deletion-preview')->assertOk()->assertJsonPath('data.practiceCount', 1);
        $this->deleteJson($url, [
            'expectedVersion' => $entry->version,
            'expectedConversationRevision' => $preview->json('data.revision'),
        ])->assertNoContent();
        app(ProcessPractice::class)->handle($operation->id, 'topics', 0, 1);
        $this->assertModelMissing($operation);
        $this->assertDatabaseMissing('journal_practice_sessions', ['id' => $session['id']]);
        $this->assertDatabaseMissing('journal_analyses', ['entry_id' => $entry->id]);
    }

    public function test_entry_deleted_before_job_start_does_not_leave_running_work(): void
    {
        Queue::fake();
        $session = $this->prepare($this->source())->assertOk()->json('data');
        $operation = PracticeOperation::where('session_id', $session['id'])->sole();
        $operation->session->entry->delete();
        app(ProcessPractice::class)->handle($operation->id, 'topics', 0, 1);
        $this->assertSame('failed', $operation->fresh()->status);
    }

    public function test_retry_after_quality_rejection_generates_a_new_lesson(): void
    {
        $source = $this->source();
        $provider = $this->mock(PracticeProvider::class);
        $provider->shouldReceive('generate')->with('topics', \Mockery::any())->andReturn(PracticeFixture::topics());
        $provider->shouldReceive('generate')->with('lesson', \Mockery::any())->times(4)->andReturn(PracticeFixture::lesson());
        $provider->shouldReceive('generate')->with('review', \Mockery::any())->times(4)->andReturn(
            ['approved' => false, 'issues' => 'Unnatural context.'],
            ['approved' => false, 'issues' => 'Still unnatural.'],
            ['approved' => true, 'issues' => '']);
        $session = $this->prepare($source)->assertOk()->json('data');
        $this->turn($session, 'select', ['topicIds' => ['point-1']])->assertOk()->assertJsonPath('data.state.lesson', null);
        $this->postJson('/api/journal/practice/'.$session['id'].'/retry')->assertOk()
            ->assertJsonPath('data.state.phase', 'explanation')->assertJsonPath('data.error', null);
    }
}
