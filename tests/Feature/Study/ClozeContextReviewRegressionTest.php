<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Media\Models\MediaAsset;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ClozePilotRotation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeContextReviewRegressionTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_copying_over_existing_content_keeps_only_confirmed_source_audio(): void
    {
        ['target' => $target, 'production' => $card, 'user' => $user] = $this->pilot();
        $audio = MediaAsset::factory()->for($user)->create(['disk' => 'media', 'mime_type' => 'audio/mpeg']);
        Storage::disk('media')->put($audio->path, 'full sentence fixture');
        $source = Card::factory()->create(['deck_id' => $card->deck_id, 'answer_json' => [
            'expression' => '会議を延期しました。', 'expressionReading' => '会議[かいぎ]を 延期[えんき]しました。',
            'meaning' => 'We postponed the meeting.', 'answerAudio' => ['id' => $audio->id, 'source' => 'recorded'],
        ]]);
        $contexts = ClozePilotContext::query()->where('target_id', $target->id)->orderBy('id')->get();
        $payload = ['action' => 'copy', 'expectedVersion' => 0, 'sourceCardId' => $source->id,
            'sourceRevision' => 0, 'sameSenseConfirmed' => true, 'audioMatchesConfirmed' => false];
        $this->putJson($this->url($target->id, $contexts[0]->id), $payload)->assertOk()->assertJsonPath('context.draft.audio_asset_id', null);
        $this->assertFalse($card->mediaAssets()->whereKey($audio->id)->exists());
        $payload['audioMatchesConfirmed'] = true;
        $this->putJson($this->url($target->id, $contexts[1]->id), $payload)->assertOk()
            ->assertJsonPath('context.draft.audio_asset_id', $audio->id)
            ->assertJsonPath('context.draft.audio_source', 'recorded');
        $this->assertTrue($card->mediaAssets()->whereKey($audio->id)->exists());
        $source->answer_json = [...$source->answer_json, 'answerAudio' => ['id' => $audio->id, 'source' => 'legacy-upload']];
        $source->saveOrFail();
        $payload['sourceRevision'] = $source->fresh()->content_revision;
        $this->putJson($this->url($target->id, $contexts[2]->id), $payload)->assertOk()
            ->assertJsonPath('context.draft.audio_asset_id', $audio->id)
            ->assertJsonPath('context.draft.audio_source', null);
    }

    public function test_reenabled_context_joins_the_current_rotation_cycle(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $context = ClozePilotContext::query()->where('target_id', $target->id)->firstOrFail();
        $target->remaining_context_ids = [];
        $target->saveOrFail();
        $this->putJson($this->url($target->id, $context->id), ['action' => 'disable', 'expectedVersion' => 0])->assertOk();
        $this->putJson($this->url($target->id, $context->id), ['action' => 'enable', 'expectedVersion' => 1])->assertOk();
        $this->assertSame([$context->id], $target->fresh()->remaining_context_ids);
        $next = DB::transaction(fn () => app(ClozePilotRotation::class)->next($target->fresh(), $card));
        $this->assertSame($context->id, $next->id);
    }

    public function test_legacy_hinted_and_unrecognized_bundles_do_not_break_the_context_list(): void
    {
        ['target' => $target] = $this->pilot();
        $contexts = ClozePilotContext::query()->where('target_id', $target->id)->orderBy('id')->get();
        $bundle = $contexts[0]->bundle;
        $bundle['prompt']['clozeText'] = '雨で試合を{{c2::延期しました::postponed}}。';
        $contexts[0]->bundle = $bundle;
        $contexts[0]->saveOrFail();
        $bundle['prompt']['clozeText'] = 'no blank';
        $contexts[1]->bundle = $bundle;
        $contexts[1]->saveOrFail();
        $this->getJson('/api/study/cloze-pilot/'.$target->id.'/contexts')->assertOk()
            ->assertJsonPath('contexts.0.published.blank_start', 5)
            ->assertJsonPath('contexts.1.published', null);
    }

    public function test_foreign_context_and_source_ids_are_hidden(): void
    {
        ['target' => $target, 'user' => $user] = $this->pilot();
        ['target' => $foreignTarget, 'production' => $source] = $this->pilot();
        $foreignContext = ClozePilotContext::query()->where('target_id', $foreignTarget->id)->firstOrFail();
        $context = ClozePilotContext::query()->where('target_id', $target->id)->firstOrFail();
        $this->actingAs($user);
        $this->putJson($this->url($target->id, $foreignContext->id), ['action' => 'disable', 'expectedVersion' => 0])->assertNotFound();
        $this->putJson($this->url($target->id, $context->id), ['action' => 'copy', 'expectedVersion' => 0,
            'sourceCardId' => $source->id, 'sourceRevision' => 0, 'sameSenseConfirmed' => true, 'audioMatchesConfirmed' => true])->assertNotFound();
    }

    private function url(string $target, string $context): string
    {
        return '/api/study/cloze-pilot/'.$target.'/contexts/'.$context;
    }
}
