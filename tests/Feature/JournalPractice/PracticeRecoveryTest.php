<?php

namespace Tests\Feature\JournalPractice;

use App\Domain\JournalPractice\Actions\PracticeDispatch;
use App\Domain\JournalPractice\Models\PracticeOperation;
use App\Domain\JournalPractice\Services\PracticeProvider;
use Illuminate\Support\Facades\Queue;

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

    public function test_retry_after_quality_rejection_generates_a_new_lesson(): void
    {
        $source = $this->source();
        $provider = $this->mock(PracticeProvider::class);
        $provider->shouldReceive('generate')->with('topics', \Mockery::any())->andReturn(PracticeFixture::topics());
        $provider->shouldReceive('generate')->with('lesson', \Mockery::any())->times(3)->andReturn(PracticeFixture::lesson());
        $provider->shouldReceive('generate')->with('review', \Mockery::any())->times(3)->andReturn(
            ['approved' => false, 'issues' => 'Unnatural context.'],
            ['approved' => false, 'issues' => 'Still unnatural.'],
            ['approved' => true, 'issues' => '']);
        $session = $this->prepare($source)->assertOk()->json('data');
        $this->turn($session, 'select', ['topicIds' => ['point-1']])->assertOk()->assertJsonPath('data.state.lesson', null);
        $this->postJson('/api/journal/practice/'.$session['id'].'/retry')->assertOk()
            ->assertJsonPath('data.state.phase', 'explanation')->assertJsonPath('data.error', null);
    }
}
