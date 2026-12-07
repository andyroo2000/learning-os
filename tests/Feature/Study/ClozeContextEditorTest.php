<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeContextEditorTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    private string $targetId;

    public function test_publication_preserves_an_inflight_snapshot_and_creates_no_schedule(): void
    {
        ['target' => $target, 'definition' => $definition] = $this->editorPilot();
        $attempt = $this->beginPilot($target->id);
        $contextId = $attempt['contextId'];
        $source = collect($definition['contexts'])->firstWhere('id', $contextId);
        $sentence = preg_replace('/\{\{c1::([^{}]+)\}\}/u', '$1', $source['cloze_text']);
        $content = [...$this->content($definition), 'sentence' => $sentence, 'reading' => $source['reading'],
            'audio_text' => $sentence, 'audio_asset_id' => $source['audio_asset_id'], 'blank_start' => mb_strpos($sentence, '延期')];
        $this->edit($contextId, 'save', 0, ['content' => $content])->assertOk();
        $this->edit($contextId, 'publish', 1)->assertOk()
            ->assertJsonPath('context.revision', 2)
            ->assertJsonPath('context.bundle.answer.meaning', $content['translation']);
        $this->assertSame($attempt['card'], $this->beginPilot($target->id)['card']);
        $this->assertDatabaseCount('cards', 2);
        $this->assertDatabaseCount('card_review_events', 0);
        $this->assertDatabaseCount('cloze_context_revisions', 2);
        $this->assertDatabaseHas('cloze_pilot_attempts', ['id' => $attempt['id'], 'context_revision' => 1]);
    }

    public function test_disabling_a_context_invalidates_pending_attempts_without_grading(): void
    {
        ['target' => $target] = $this->editorPilot();
        $attempt = $this->beginPilot($target->id);
        $this->edit($attempt['contextId'], 'disable', 0)->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertConflict();
        $next = $this->beginPilot($target->id);
        $this->assertNotSame($attempt['contextId'], $next['contextId']);
        $this->assertDatabaseCount('card_review_events', 0);
    }

    public function test_draft_text_changes_invalidate_audio_but_translation_changes_keep_it(): void
    {
        ['target' => $target, 'definition' => $definition] = $this->editorPilot();
        $id = strtolower((string) Str::ulid());
        $content = $this->content($definition);
        $this->edit($id, 'save', 0, ['content' => $content])->assertOk();
        $content['translation'] = 'The game was postponed because of rain.';
        $this->edit($id, 'save', 1, ['content' => $content])->assertOk()
            ->assertJsonPath('context.draft.audio_asset_id', $content['audio_asset_id']);
        $content['sentence'] = '雪で試合を延期しました。';
        $this->edit($id, 'save', 2, ['content' => $content])->assertOk()
            ->assertJsonPath('context.draft.audio_asset_id', null);
        $this->edit($id, 'publish', 3)->assertUnprocessable();
    }

    public function test_exact_occurrence_selection_and_revision_conflicts(): void
    {
        ['target' => $target, 'definition' => $definition] = $this->editorPilot();
        $content = [...$this->content($definition), 'sentence' => '日本から日本に来ました。',
            'reading' => '日本[にほん]から 日本[にほん]に 来[き]ました。', 'audio_text' => '日本から日本に来ました。',
            'blank_start' => 4, 'blank_length' => 2];
        $id = strtolower((string) Str::ulid());
        $this->edit($id, 'save', 0, ['content' => $content])->assertOk();
        $this->edit($id, 'save', 0, ['content' => $content])->assertConflict();
        $this->edit($id, 'publish', 1)->assertOk()
            ->assertJsonPath('context.bundle.prompt.clozeText', '日本から{{c1::日本}}に来ました。');
    }

    public function test_copy_keeps_source_progress_and_retains_owned_audio_with_provenance(): void
    {
        ['target' => $target, 'production' => $production, 'definition' => $definition] = $this->editorPilot();
        $content = $this->content($definition);
        $content['sentence'] = '明日'.$content['sentence'];
        $content['reading'] = '明日[あした] '.$content['reading'];
        $content['audio_text'] = $content['sentence'];
        $content['blank_start'] += 2;
        $source = Card::factory()->create(['deck_id' => $production->deck_id, 'card_type' => CardType::Recognition,
            'answer_json' => ['expression' => $content['sentence'], 'expressionReading' => $content['reading'],
                'meaning' => $content['translation'], 'answerAudio' => ['id' => $content['audio_asset_id']]]]);
        $before = $source->fresh()->getAttributes();
        $id = strtolower((string) Str::ulid());
        $this->edit($id, 'copy', 0, ['sourceCardId' => $source->id, 'sourceRevision' => $source->content_revision,
            'sameSenseConfirmed' => true, 'audioMatchesConfirmed' => true])->assertOk()
            ->assertJsonPath('context.draft.source_card_id', $source->id);
        $this->assertSame($before, $source->fresh()->getAttributes());
        $this->assertTrue($production->mediaAssets()->whereKey($content['audio_asset_id'])->exists());
        $this->edit($id, 'save', 1, ['content' => $content])->assertOk();
        $this->edit($id, 'publish', 2)->assertOk()
            ->assertJsonPath('context.published.source_card_id', $source->id);
    }

    public function test_other_users_cannot_read_or_modify_contexts(): void
    {
        ['target' => $target] = $this->editorPilot();
        $context = ClozePilotContext::query()->where('target_id', $target->id)->firstOrFail();
        $this->actingAs(User::factory()->create());
        $this->getJson('/api/study/cloze-pilot/'.$target->id.'/contexts')->assertNotFound();
        $this->edit($context->id, 'remove', 0)->assertNotFound();
        $this->assertNull($context->fresh()->disabled_at);
    }

    public function test_preview_records_exposure_without_grading_and_removal_keeps_history(): void
    {
        ['target' => $target] = $this->editorPilot();
        $attempt = $this->beginPilot($target->id);
        $previewId = strtolower((string) Str::ulid());
        $this->edit($attempt['contextId'], 'preview', 0, ['previewId' => $previewId])->assertOk();
        $this->edit($attempt['contextId'], 'preview', 0, ['previewId' => $previewId])->assertOk();
        $this->assertDatabaseCount('cloze_pilot_attempts', 2);
        $this->assertDatabaseHas('cloze_pilot_attempts', ['context_id' => $attempt['contextId'], 'status' => 'preview']);
        $this->edit($attempt['contextId'], 'remove', 0)->assertOk();
        $this->assertDatabaseHas('cloze_pilot_attempts', ['id' => $attempt['id'], 'status' => 'stale']);
        $this->assertDatabaseCount('cloze_pilot_contexts', 3);
        $this->assertDatabaseCount('card_review_events', 0);
        $this->edit($attempt['contextId'], 'enable', 1)->assertConflict();
    }

    public function test_voice_and_pronunciation_changes_each_require_new_audio(): void
    {
        ['definition' => $definition] = $this->editorPilot();
        foreach (['voice_id' => 'changed-voice', 'pronunciation' => 'あめでしあいをえんきしました。'] as $field => $value) {
            $id = strtolower((string) Str::ulid());
            $content = $this->content($definition);
            $this->edit($id, 'save', 0, ['content' => $content])->assertOk();
            $content[$field] = $value;
            $this->edit($id, 'save', 1, ['content' => $content])->assertOk()->assertJsonPath('context.draft.audio_asset_id', null);
        }
    }

    public function test_source_revision_and_explicit_sense_confirmation_are_required(): void
    {
        ['production' => $source] = $this->editorPilot();
        $id = strtolower((string) Str::ulid());
        $copy = ['sourceCardId' => $source->id, 'sourceRevision' => $source->content_revision + 1,
            'sameSenseConfirmed' => true, 'audioMatchesConfirmed' => false];
        $this->edit($id, 'copy', 0, $copy)->assertConflict();
        $copy['sourceRevision'] = $source->content_revision;
        $copy['sameSenseConfirmed'] = false;
        $this->edit($id, 'copy', 0, $copy)->assertUnprocessable();
        $this->assertDatabaseMissing('cloze_pilot_contexts', ['id' => $id]);
    }

    public function test_disabled_duplicate_cannot_be_reenabled(): void
    {
        ['definition' => $definition] = $this->editorPilot();
        $first = strtolower((string) Str::ulid());
        $second = strtolower((string) Str::ulid());
        $content = $this->content($definition);
        $content['sentence'] = '昨日'.$content['sentence'];
        $content['reading'] = '昨日[きのう] '.$content['reading'];
        $content['audio_text'] = $content['sentence'];
        $content['blank_start'] += 2;
        $this->edit($first, 'save', 0, ['content' => $content])->assertOk();
        $this->edit($first, 'publish', 1)->assertOk();
        $this->edit($first, 'disable', 2)->assertOk();
        $this->edit($second, 'save', 0, ['content' => $content])->assertOk();
        $this->edit($second, 'publish', 1)->assertOk();
        $this->edit($first, 'enable', 3)->assertUnprocessable();
        $this->assertNotNull(ClozePilotContext::findOrFail($first)->disabled_at);
    }

    private function editorPilot(): array
    {
        $fixture = $this->pilot();
        $this->targetId = $fixture['target']->id;

        return $fixture;
    }

    private function content(array $definition): array
    {
        return ['sentence' => '雨で試合を延期しました。', 'blank_start' => 5, 'blank_length' => 6,
            'reading' => '雨[あめ]で 試合[しあい]を 延期[えんき]しました。',
            'translation' => 'We postponed the game because of rain.', 'cue' => 'postponed',
            'audio_asset_id' => $definition['contexts'][0]['audio_asset_id'], 'audio_text' => '雨で試合を延期しました。'];
    }

    private function edit(string $context, string $action, int $version, array $extra = [])
    {
        return $this->putJson('/api/study/cloze-pilot/'.$this->targetId.'/contexts/'.$context, [
            'action' => $action, 'expectedVersion' => $version, ...$extra,
        ]);
    }
}
