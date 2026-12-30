<?php

namespace Tests\Feature\Journal;

use App\Domain\Journal\Enums\JournalAnalysisStatus;
use App\Domain\Journal\Models\JournalAnalysis;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\Journal\Services\GenerateJournalFeedback;
use App\Jobs\AnalyzeJournalEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use Tests\Unit\Journal\JournalFeedbackFixture;

final class JournalStalledFeedbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_abandoned_reservation_can_be_retried_before_the_study_worker_lease_expires(): void
    {
        $this->freezeTime();
        config(['queue.default' => 'database', 'queue.connections.database.retry_after' => 3660]);
        $queue = Queue::connection('database');
        $entry = JournalEntry::factory()->for($this->signIn())->create(['body' => '映画を見ますた。']);
        $url = '/api/journal/entries/'.$entry->id;
        $submit = fn () => $this->postJson($url.'/submit', ['expectedVersion' => 1])->assertAccepted();
        $id = $submit()->json('data.id');
        $abandoned = $queue->pop('default');
        $this->assertNotNull($abandoned);
        $this->travel(180)->seconds();
        $this->getJson($url.'/analysis')->assertOk()->assertJsonPath('data.status', 'queued');
        $this->travel(15)->seconds();
        $this->getJson($url.'/analysis')->assertOk()->assertJsonPath('data.status', 'queued');
        $this->travel(1)->seconds();
        $this->assertNull($queue->pop('default'));
        $this->getJson($url.'/analysis')->assertOk()->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.result', null)->assertJsonPath('entry.body', $entry->body);
        $submit()->assertJsonPath('data.id', $id)->assertJsonPath('data.status', 'queued');
        $this->mock(GenerateJournalFeedback::class)->expects('handle')->once()->andReturn(JournalFeedbackFixture::result());
        $queue->pop('default')->fire();
        $abandoned->fire();
        (new AnalyzeJournalEntry($id))->failed(null);
        $this->getJson($url.'/analysis')->assertOk()->assertJsonPath('data.status', 'ready');
        $this->assertDatabaseCount('journal_analyses', 1);
    }

    public function test_polling_does_not_mutate_a_slow_attempt_and_retry_invalidates_late_failure(): void
    {
        Queue::fake();
        $entry = JournalEntry::factory()->for($this->signIn())->create(['body' => '映画を見ますた。']);
        $url = '/api/journal/entries/'.$entry->id;
        $id = $this->postJson($url.'/submit', ['expectedVersion' => 1])->assertAccepted()->json('data.id');
        $job = new AnalyzeJournalEntry($id);
        $analysis = JournalAnalysis::findOrFail($id);
        $analysis->forceFill(['status' => JournalAnalysisStatus::Processing, 'attempt_id' => $job->attempt->token, 'processing_started_at' => now()])->save();
        $this->travel(196)->seconds();
        $this->getJson($url.'/analysis')->assertOk()->assertJsonPath('data.status', 'failed');
        $this->assertSame(JournalAnalysisStatus::Processing, $analysis->fresh()->status);
        $this->postJson($url.'/submit', ['expectedVersion' => 1])->assertAccepted()->assertJsonPath('data.id', $id);
        $job->failed(null);
        $this->assertSame(JournalAnalysisStatus::Queued, $analysis->fresh()->status);
        $this->assertNull($analysis->fresh()->attempt_id);
    }
}
