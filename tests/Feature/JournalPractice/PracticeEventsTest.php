<?php

namespace Tests\Feature\JournalPractice;

use Illuminate\Support\Facades\Queue;

class PracticeEventsTest extends PracticeTestCase
{
    public function test_completed_state_sends_a_content_free_update(): void
    {
        $session = $this->exercise();
        $response = $this->get('/api/journal/practice/'.$session['id'].'/events?version='.$session['version'])
            ->assertOk()->assertHeader('X-Accel-Buffering', 'no');
        $this->assertSame("data: changed\n\n", $response->streamedContent());
    }

    public function test_pending_connection_recovers_on_other_databases(): void
    {
        Queue::fake();
        $session = $this->prepare($this->source())->json('data');
        $response = $this->get('/api/journal/practice/'.$session['id'].'/events?version='.$session['version'])->assertOk();
        $this->assertSame("data: retry\n\n", $response->streamedContent());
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
