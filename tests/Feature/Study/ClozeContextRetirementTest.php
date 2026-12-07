<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Flashcards\Models\Deck;
use App\Domain\Reviews\Support\CardReviewStateSnapshot;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeContextRetirementTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_publication_and_retirement_are_atomic_and_preserve_manual_state(): void
    {
        $f = $this->copied();
        $before = CardReviewStateSnapshot::beforeReview($f['source']);
        $this->publish($f)->assertOk()->assertJsonPath('context.revision', 1);
        $source = $f['source']->fresh();
        $this->assertSame($before, CardReviewStateSnapshot::beforeReview($source));
        $this->assertSame($f['target']->id, $source->cloze_pilot_target_id);
        $this->assertSame('duplicate_production', $f['target']->fresh()->policy_settings['roles'][$source->id]);
        $this->assertSame($f['version'] + 1, $f['target']->fresh()->policy_version);
        $this->assertDatabaseCount('card_review_events', 0);
        $this->publish($f)->assertConflict();
        $this->assertSame(1, ClozePilotContext::findOrFail($f['id'])->revision);
    }

    public function test_default_publication_keeps_source_schedule_independent(): void
    {
        $f = $this->copied();
        $this->putJson($f['url'], ['action' => 'publish', 'expectedVersion' => 2])->assertOk();
        $this->assertNull($f['source']->fresh()->cloze_pilot_target_id);
        $this->assertSame($f['version'], $f['target']->fresh()->policy_version);
    }

    public function test_stale_source_and_policy_leave_draft_and_source_unchanged(): void
    {
        $f = $this->copied();
        Card::query()->whereKey($f['source']->id)->increment('content_revision');
        $this->publish($f)->assertConflict();
        Card::query()->whereKey($f['source']->id)->decrement('content_revision');
        $f['target']->increment('policy_version');
        $this->publish($f)->assertConflict();
        $this->assertDraftAndIndependent($f);
    }

    public function test_incomplete_context_rolls_back_retirement(): void
    {
        $f = $this->copied();
        $context = ClozePilotContext::findOrFail($f['id']);
        $context->draft = [...$context->draft, 'audio_asset_id' => null];
        $context->saveOrFail();
        $this->publish($f)->assertUnprocessable();
        $this->assertDraftAndIndependent($f);
    }

    public function test_recognition_and_grouped_sources_are_protected(): void
    {
        $f = $this->copied(CardType::Recognition);
        $this->publish($f)->assertUnprocessable();
        $this->assertDraftAndIndependent($f);
        $f = $this->copied(CardType::Cloze, strtolower((string) Str::ulid()));
        $this->publish($f)->assertUnprocessable();
        $this->assertDraftAndIndependent($f);
    }

    public function test_retirement_requires_explicit_confirmation_and_policy_version(): void
    {
        $f = $this->copied();
        $this->putJson($f['url'], ['action' => 'publish', 'expectedVersion' => 2, 'retireSource' => true])
            ->assertUnprocessable()->assertJsonValidationErrors(['expectedPolicyVersion', 'retireSameSenseConfirmed']);
        $this->assertDraftAndIndependent($f);
    }

    public function test_retirement_fields_are_ignored_for_draft_save_and_explicit_keep(): void
    {
        $f = $this->copied();
        $content = ClozePilotContext::findOrFail($f['id'])->draft;
        $this->putJson($f['url'], ['action' => 'save', 'expectedVersion' => 2, 'content' => $content,
            'retireSource' => true])->assertOk();
        $this->assertDraftAndIndependent($f);
        $this->putJson($f['url'], ['action' => 'publish', 'expectedVersion' => 3, 'retireSource' => false,
            'expectedPolicyVersion' => -10])->assertOk();
        $this->assertNull($f['source']->fresh()->cloze_pilot_target_id);
    }

    public function test_source_deleted_after_copy_cannot_be_retired(): void
    {
        $f = $this->copied();
        $f['source']->delete();
        $this->publish($f)->assertNotFound();
        $this->assertSame(0, ClozePilotContext::findOrFail($f['id'])->revision);
    }

    public function test_source_moved_to_another_owner_is_hidden(): void
    {
        $f = $this->copied();
        $deck = Deck::factory()->create();
        $f['source']->forceFill(['deck_id' => $deck->id])->saveOrFail();
        $this->publish($f)->assertNotFound();
        $this->assertDraftAndIndependent($f);
    }

    public function test_source_assigned_to_another_target_is_protected(): void
    {
        $f = $this->copied();
        $other = $this->pilot();
        $this->actingAs($f['user']);
        $f['source']->forceFill(['cloze_pilot_target_id' => $other['target']->id])->saveOrFail();
        $this->publish($f)->assertUnprocessable();
        $this->assertSame($other['target']->id, $f['source']->fresh()->cloze_pilot_target_id);
        $this->assertSame(0, ClozePilotContext::findOrFail($f['id'])->revision);
    }

    private function assertDraftAndIndependent(array $f): void
    {
        $this->assertSame(0, ClozePilotContext::findOrFail($f['id'])->revision);
        $this->assertNull($f['source']->fresh()->cloze_pilot_target_id);
    }

    private function publish(array $f)
    {
        return $this->putJson($f['url'], ['action' => 'publish', 'expectedVersion' => 2, 'retireSource' => true,
            'expectedPolicyVersion' => $f['version'], 'retireSameSenseConfirmed' => true]);
    }

    private function copied(CardType $type = CardType::Cloze, ?string $group = null): array
    {
        $f = $this->pilot();
        $content = ['sentence' => '明日も試合を延期します。', 'reading' => '明日[あした]も 試合[しあい]を 延期[えんき]します。',
            'translation' => 'We will postpone the game tomorrow too.', 'blank_start' => 6, 'blank_length' => 5,
            'audio_asset_id' => $f['definition']['contexts'][0]['audio_asset_id'], 'audio_text' => '明日も試合を延期します。'];
        $source = Card::factory()->create(['deck_id' => $f['production']->deck_id, 'card_type' => $type, 'variant_group_id' => $group,
            'study_status' => CardStudyStatus::Suspended, 'introduced_at' => now()->subDays(10),
            'answer_json' => ['restoredText' => $content['sentence'], 'restoredTextReading' => $content['reading'],
                'meaning' => $content['translation'], 'answerAudio' => ['id' => $content['audio_asset_id']]]]);
        $id = strtolower((string) Str::ulid());
        $url = '/api/study/cloze-pilot/'.$f['target']->id.'/contexts/'.$id;
        $this->putJson($url, ['action' => 'copy', 'expectedVersion' => 0, 'sourceCardId' => strtoupper($source->id),
            'sourceRevision' => $source->content_revision, 'sameSenseConfirmed' => true, 'audioMatchesConfirmed' => true])->assertOk();
        $this->putJson($url, ['action' => 'save', 'expectedVersion' => 1, 'content' => $content])->assertOk();

        return [...$f, 'source' => $source, 'id' => $id, 'url' => $url, 'version' => $f['target']->fresh()->policy_version];
    }
}
