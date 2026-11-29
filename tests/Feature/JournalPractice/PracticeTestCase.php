<?php

namespace Tests\Feature\JournalPractice;

use App\Domain\Journal\Models\JournalAnalysis;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\JournalPractice\Services\PracticeProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

abstract class PracticeTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    protected function source(): JournalAnalysis
    {
        $user = $this->signIn();
        $source = PracticeFixture::source();
        $entry = JournalEntry::factory()->create(['user_id' => $user->id, 'body' => $source['body']]);

        return JournalAnalysis::factory()->create(['entry_id' => $entry->id, 'status' => 'ready',
            'source_body' => $source['body'], 'result' => ['segments' => $source['segments']]]);
    }

    protected function provider(): void
    {
        $this->mock(PracticeProvider::class)->shouldReceive('generate')->andReturnUsing(fn ($stage, $context) => match ($stage) {
            'topics' => PracticeFixture::topics(), 'lesson' => PracticeFixture::lesson(),
            'review' => ['approved' => true, 'issues' => ''],
            'feedback' => PracticeFixture::feedback($context['input']['text']),
            'message' => ['message' => 'This describes the past.', 'examples' => []],
        });
    }

    protected function prepare(JournalAnalysis $analysis): TestResponse
    {
        return $this->postJson('/api/journal/entries/'.$analysis->entry_id.'/practice', ['analysisId' => strtoupper($analysis->id)]);
    }

    protected function turn(array $session, string $action, array $extra = []): TestResponse
    {
        return $this->postJson('/api/journal/practice/'.$session['id'].'/turn', [
            'requestId' => (string) Str::uuid(), 'expectedVersion' => $session['version'], 'action' => $action, ...$extra,
        ]);
    }

    protected function exercise(): array
    {
        $source = $this->source();
        $this->provider();
        $session = $this->prepare($source)->assertOk()->json('data');
        $session = $this->turn($session, 'select', ['topicIds' => ['point-1']])->assertOk()->json('data');

        return $this->turn($session, 'ready')->assertOk()->json('data');
    }
}
