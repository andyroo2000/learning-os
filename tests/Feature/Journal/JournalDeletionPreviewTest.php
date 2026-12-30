<?php

namespace Tests\Feature\Journal;

use App\Domain\Journal\Enums\JournalAnalysisStatus;
use App\Domain\Journal\Models\JournalAnalysis;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\Journal\Support\JournalQuestions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Unit\Journal\JournalFeedbackFixture;

class JournalDeletionPreviewTest extends TestCase
{
    use RefreshDatabase;

    private function ready(): array
    {
        Queue::fake();
        Storage::fake('local');
        $entry = JournalEntry::factory()->for($this->signIn())->create(['body' => '映画を見ますた。']);
        $analysis = JournalAnalysis::factory()->for($entry, 'entry')->create([
            'source_version' => 1, 'source_body' => $entry->body, 'status' => JournalAnalysisStatus::Ready,
            'result' => JournalFeedbackFixture::result(),
        ]);

        return ['/api/journal/entries/'.$entry->id, $analysis];
    }

    private function confirmation(string $url, int $replies = 0): array
    {
        $data = $this->getJson($url.'/deletion-preview')->assertOk()->assertJsonPath('data.replyCount', $replies)
            ->assertJsonPath('data.version', 1)->assertJsonMissingPath('data.body')->json('data');

        return ['expectedVersion' => 1, 'expectedConversationRevision' => $data['revision']];
    }

    public function test_new_reply_and_later_child_edit_require_new_confirmation(): void
    {
        [$url, $analysis] = $this->ready();
        $before = $this->confirmation($url);
        $child = $this->postJson($url.'/conversation', [
            'id' => (string) Str::ulid(), 'questionId' => JournalQuestions::record($analysis)->id, 'body' => '友達と見た。',
        ])->assertCreated()->json('data');
        $this->deleteJson($url, $before)->assertConflict();
        $after = $this->confirmation($url, 1);
        $childUrl = '/api/journal/entries/'.$child['id'];
        $this->getJson($childUrl.'/deletion-preview')->assertNotFound();
        $this->putJson($childUrl, [
            'title' => null, 'body' => '家族と見た。', 'entryDate' => $child['entryDate'], 'expectedVersion' => 1,
        ])->assertOk();
        $this->deleteJson($url, $after)->assertConflict();
        $this->getJson($childUrl)->assertOk()->assertJsonPath('data.body', '家族と見た。');
        $latest = $this->confirmation($url, 1);
        $this->deleteJson($url, $latest)->assertNoContent();
        $this->deleteJson($url, $before)->assertNoContent();
        $this->getJson($url.'/deletion-preview')->assertNotFound();
    }

    public function test_final_edit_invalidates_preview_without_advancing_draft_version(): void
    {
        [$url, $analysis] = $this->ready();
        $before = $this->confirmation($url);
        $this->putJson($url.'/corrected', [
            'analysisId' => $analysis->id, 'expectedRevision' => 0, 'text' => '星のパン屋を見ました。',
        ])->assertOk();
        $this->deleteJson($url, $before)->assertConflict();
        $this->deleteJson($url, $this->confirmation($url))->assertNoContent();
    }

    public function test_invalid_confirmations_and_foreign_entries_are_rejected(): void
    {
        [$url] = $this->ready();
        foreach (['', null, 'bad', []] as $bad) {
            $this->deleteJson($url, ['expectedVersion' => 1, 'expectedConversationRevision' => $bad])->assertUnprocessable();
        }
        $foreign = JournalEntry::factory()->create();
        $this->getJson('/api/journal/entries/'.$foreign->id.'/deletion-preview')->assertNotFound();
        $this->deleteJson('/api/journal/entries/'.$foreign->id, $this->confirmation($url))->assertNotFound();
    }
}
