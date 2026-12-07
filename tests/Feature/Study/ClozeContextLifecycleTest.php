<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeContextLifecycleTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_draft_preview_is_exposure_only_and_foreign_identity_is_hidden(): void
    {
        ['target' => $target, 'user' => $user, 'production' => $card] = $this->pilot();
        $card->refresh();
        $contextId = strtolower((string) Str::ulid());
        $url = '/api/study/cloze-pilot/'.$target->id.'/contexts/'.$contextId;
        $this->putJson($url, ['action' => 'save', 'expectedVersion' => 0, 'content' => ['sentence' => '雨です。']])->assertOk();
        $previewId = strtolower((string) Str::ulid());
        $this->putJson($url, ['action' => 'preview', 'expectedVersion' => 1, 'previewId' => $previewId])->assertOk();
        $attempt = ClozePilotAttempt::query()->findOrFail($previewId);
        $this->assertSame('preview', $attempt->status);
        $this->assertSame(0, $attempt->context_revision);
        $this->assertSame($card->getRawOriginal(), $card->fresh()->getRawOriginal());
        ['target' => $foreign] = $this->pilot();
        $foreignAttempt = $this->beginPilot($foreign->id);
        $this->actingAs($user);
        $this->putJson($url, ['action' => 'preview', 'expectedVersion' => 1, 'previewId' => $foreignAttempt['id']])->assertNotFound();
    }

    public function test_publish_restores_removed_context_and_rejects_stale_retry(): void
    {
        ['target' => $target] = $this->pilot();
        $context = ClozePilotContext::query()->where('target_id', $target->id)->firstOrFail();
        $url = '/api/study/cloze-pilot/'.$target->id.'/contexts/'.$context->id;
        $content = $this->getJson('/api/study/cloze-pilot/'.$target->id.'/contexts')->json('contexts.0.published');
        $this->putJson($url, ['action' => 'save', 'expectedVersion' => 0, 'content' => $content])->assertOk();
        $this->putJson($url, ['action' => 'remove', 'expectedVersion' => 1])->assertOk();
        $this->putJson($url, ['action' => 'publish', 'expectedVersion' => 2])->assertOk()->assertJsonPath('context.removedAt', null);
        $this->putJson($url, ['action' => 'publish', 'expectedVersion' => 2])->assertConflict();
        $this->assertSame(2, $context->fresh()->revision);
    }

    public function test_reporting_invalidates_a_stale_editor(): void
    {
        ['target' => $target] = $this->pilot();
        $attempt = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $attempt['id'], 'report')->assertOk();
        $this->putJson('/api/study/cloze-pilot/'.$target->id.'/contexts/'.$attempt['contextId'], [
            'action' => 'save', 'expectedVersion' => 0, 'content' => ['sentence' => '雨です。'],
        ])->assertConflict();
    }

    public function test_malformed_source_audio_returns_validation_error(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $source = Card::factory()->create(['deck_id' => $card->deck_id,
            'answer_json' => ['expression' => '雨です。', 'answerAudio' => ['filename' => 'missing.mp3']]]);
        $this->putJson('/api/study/cloze-pilot/'.$target->id.'/contexts/'.Str::ulid(), [
            'action' => 'copy', 'expectedVersion' => 0, 'sourceCardId' => $source->id, 'sourceRevision' => 0,
            'sameSenseConfirmed' => true, 'audioMatchesConfirmed' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('audio.id');
    }
}
