<?php

namespace Tests\Feature\JournalPractice;

use App\Domain\JournalPractice\Models\PracticeOperation;
use App\Domain\JournalPractice\Models\PracticeSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

class PracticeEventsTest extends PracticeTestCase
{
    public function test_completed_state_sends_a_content_free_update(): void
    {
        $session = $this->exercise();
        $response = $this->get('/api/journal/practice/'.$session['id'].'/events?version='.$session['version'])
            ->assertOk()->assertHeader('X-Accel-Buffering', 'no');
        $this->assertSame("retry: 4000\ndata: changed\n\n", $response->streamedContent());
    }

    public function test_pending_connection_recovers_on_other_databases(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            $this->markTestSkipped('The PostgreSQL listener is exercised separately.');
        }
        Queue::fake();
        $session = $this->prepare($this->source())->json('data');
        $response = $this->get('/api/journal/practice/'.$session['id'].'/events?version='.$session['version'])->assertOk();
        $this->assertSame("retry: 4000\ndata: retry\n\n", $response->streamedContent());
    }

    public function test_an_expired_turn_wakes_the_client_without_mutating_it_in_the_stream(): void
    {
        Queue::fake();
        $session = $this->prepare($this->source())->json('data');
        $id = PracticeSession::findOrFail($session['id'])->pending_id;
        $op = PracticeOperation::findOrFail($id);
        $op->forceFill(['updated_at' => now()->subMinutes(4)])->save();
        $url = '/api/journal/practice/'.$session['id'];
        $result = $this->get($url.'/events?version='.$session['version'])->assertOk();
        $this->assertSame("retry: 4000\ndata: changed\n\n", $result->streamedContent());
        $this->assertSame('queued', $op->fresh()->status);
        $this->getJson($url)->assertOk()->assertJsonPath('data.busy', false);
        $this->assertSame('failed', $op->fresh()->status);
    }

    public function test_stream_checks_version_and_session_ownership(): void
    {
        $session = $this->exercise();
        $url = '/api/journal/practice/'.$session['id'].'/events';
        $this->getJson($url.'?version[]=1')->assertUnprocessable();
        $this->signIn();
        $this->getJson($url.'?version=1')->assertNotFound();
    }
}
