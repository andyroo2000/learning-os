<?php

namespace Tests\Feature\JournalPractice;

use App\Domain\JournalPractice\Models\PracticeSession;
use Illuminate\Support\Str;

class PracticeFlowTest extends PracticeTestCase
{
    public function test_topics_explanation_exercise_feedback_and_return_are_saved_without_exposing_answers(): void
    {
        $source = $this->source();
        $this->provider();
        $session = $this->prepare($source)->assertOk()->assertJsonPath('data.state.topicsReady', true)->json('data');
        $this->assertSame($session['id'], $this->prepare($source)->json('data.id'));
        $session = $this->turn($session, 'select', ['topicIds' => ['point-1']])->assertOk()->assertJsonPath('data.state.phase', 'explanation')->json('data');
        $this->assertArrayNotHasKey('rubric', $session['state']['lesson']['exercise']);
        $this->assertArrayNotHasKey('source', $session);
        $this->assertArrayNotHasKey('priorExercises', $session['state']);
        $session = $this->turn($session, 'ready')->assertOk()->assertJsonCount(1, 'data.state.turns')->json('data');
        $session = $this->turn($session, 'answer', ['text' => 'おもしろかったですよ。'])->assertOk()->assertJsonPath('data.state.phase', 'feedback')->json('data');
        $this->assertSame('おもしろかったですよ。', $session['state']['turns'][1]['segments'][0]['text']);
        $session = $this->turn($session, 'another')->assertOk()->assertJsonPath('data.state.phase', 'exercise')->json('data');
        $session = $this->turn($session, 'answer', ['text' => 'たのしかったです。'])->assertOk()->json('data');
        $session = $this->turn($session, 'next')->assertOk()->assertJsonPath('data.state.phase', 'complete')->json('data');
        $this->turn($session, 'restart')->assertOk()->assertJsonPath('data.state.phase', 'topics');
    }

    public function test_replay_preserves_whitespace_and_stale_tabs_cannot_duplicate_answers(): void
    {
        $session = $this->exercise();
        $input = ['action' => 'answer', 'text' => "  おもしろかったです。\n", 'requestId' => (string) Str::uuid(), 'expectedVersion' => $session['version']];
        $url = '/api/journal/practice/'.$session['id'].'/turn';
        $first = $this->postJson($url, $input)->assertOk()->json('data');
        $this->postJson($url, $input)->assertOk()->assertJsonPath('data.version', $first['version'])->assertJsonCount(4, 'data.state.turns');
        $this->assertSame($input['text'], $first['state']['turns'][1]['text']);
        $this->turn($session, 'answer', ['text' => 'again'])->assertConflict();
        $this->postJson($url, [...$input, 'text' => 'different'])->assertConflict();
    }

    public function test_follow_up_is_not_graded_and_does_not_advance(): void
    {
        $session = $this->exercise();
        $this->turn($session, 'next')->assertConflict();
        $result = $this->turn($session, 'message', ['text' => 'Why the past tense?'])->assertOk()->assertJsonPath('data.state.phase', 'exercise')->json('data');
        $this->assertSame([], $result['state']['turns'][1]['segments']);
        $this->assertSame('clarify', $result['state']['turns'][1]['kind']);
    }

    public function test_sessions_are_private_and_deleted_entries_cannot_be_accessed(): void
    {
        $session = $this->exercise();
        $entry = PracticeSession::findOrFail($session['id'])->entry;
        $entry->delete();
        $this->getJson('/api/journal/practice/'.$session['id'])->assertNotFound();
        $this->turn($session, 'finish')->assertNotFound();
        $entry->restore();
        $this->signIn();
        $this->getJson('/api/journal/practice/'.$session['id'])->assertNotFound();
        $this->postJson('/api/journal/entries/'.$entry->id.'/practice', ['analysisId' => $session['analysisId']])->assertNotFound();
        $this->postJson('/api/journal/practice/'.$session['id'].'/retry')->assertNotFound();
    }
}
