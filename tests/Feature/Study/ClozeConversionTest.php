<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Flashcards\Models\Deck;
use App\Domain\Media\Models\MediaAsset;
use App\Domain\Reviews\Models\CardReviewEvent;
use App\Domain\Study\ClozePilot\ClozePilotEligibility;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\Models\StudyPile;
use App\Domain\Study\Models\StudyPileChapter;
use App\Domain\Study\Models\StudyVocabVariantGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClozeConversionTest extends TestCase
{
    use RefreshDatabase;

    public function test_conversion_preserves_history_and_schedules_and_is_retry_safe(): void
    {
        ['anchor' => $anchor, 'meaning' => $meaning, 'duplicate' => $duplicate, 'input' => $input] = $this->fixture();
        $id = (string) Str::ulid();
        $before = $anchor->getRawOriginal();
        $this->putJson($this->url($id), ['definition' => $input, 'sameSenseConfirmed' => true])->assertOk();
        $this->assertNull($anchor->fresh()->cloze_pilot_target_id);
        $this->assertDatabaseCount('cloze_pilot_targets', 0);
        $this->postJson($this->url($id).'/apply')->assertOk()->assertJsonCount(3, 'target.cards');
        $this->postJson($this->url($id).'/apply')->assertOk();
        $this->assertDatabaseCount('cloze_pilot_targets', 1);
        $this->assertDatabaseCount('cloze_pilot_contexts', 2);
        $this->assertDatabaseCount('card_review_events', 1);
        foreach (['scheduler_state', 'due_at', 'introduced_at', 'study_status'] as $key) {
            $this->assertSame($before[$key], $anchor->fresh()->getRawOriginal($key));
        }
        $target = ClozePilotTarget::query()->findOrFail(strtolower($input['targetId']));
        $this->assertNull(ClozePilotEligibility::availableAt($meaning->fresh(), $target));
        $this->assertNull(ClozePilotEligibility::availableAt($duplicate->fresh(), $target));
        $target->policy_settings = [...$target->policy_settings, 'enabled' => false];
        $target->saveOrFail();
        $this->assertNotNull(ClozePilotEligibility::availableAt($duplicate->fresh(), $target));
        $this->assertSame('えんきする', $target->word_reading);
    }

    public function test_changed_card_requires_a_new_preview_and_no_partial_target_is_created(): void
    {
        ['anchor' => $anchor, 'input' => $input] = $this->fixture();
        $id = (string) Str::ulid();
        $this->putJson($this->url($id), ['definition' => $input, 'sameSenseConfirmed' => true])->assertOk();
        $anchor->due_at = now()->addDays(20);
        $anchor->saveOrFail();
        $this->postJson($this->url($id).'/apply')->assertConflict()->assertJsonPath('reason', 'conversion_stale');
        $this->assertDatabaseCount('cloze_pilot_targets', 0);
        $this->assertNull($anchor->fresh()->cloze_pilot_target_id);
    }

    public function test_foreign_plans_are_hidden_and_missing_audio_rolls_back_application(): void
    {
        ['user' => $user, 'input' => $input, 'audio' => $audio] = $this->fixture();
        $id = (string) Str::ulid();
        $this->putJson($this->url($id), ['definition' => $input, 'sameSenseConfirmed' => true])->assertOk();
        $this->actingAs(User::factory()->create());
        $this->postJson($this->url($id).'/apply')->assertNotFound();
        $this->actingAs($user);
        Storage::disk('media')->delete($audio->path);
        $this->postJson($this->url($id).'/apply')->assertUnprocessable();
        $this->assertDatabaseCount('cloze_pilot_targets', 0);
        $this->assertDatabaseCount('cloze_pilot_contexts', 0);
    }

    public function test_inactive_sources_and_delayed_introduction_survive_conversion(): void
    {
        ['user' => $user, 'anchor' => $anchor, 'input' => $input] = $this->fixture();
        $pile = new StudyPile;
        $pile->forceFill(['user_id' => $user->id, 'title' => 'Quartet', 'is_active' => false])->saveOrFail();
        $chapter = new StudyPileChapter;
        $chapter->forceFill(['pile_id' => $pile->id, 'title' => 'Chapter 1', 'is_active' => false])->saveOrFail();
        $anchor->forceFill(['book_pile_id' => $pile->id, 'book_chapter_id' => $chapter->id,
            'study_status' => CardStudyStatus::New, 'introduced_at' => null, 'due_at' => null,
            'introduction_available_at' => now()->addDays(2)])->saveOrFail();
        $id = (string) Str::ulid();
        $this->putJson($this->url($id), ['definition' => $input, 'sameSenseConfirmed' => true])->assertOk();
        $this->postJson($this->url($id).'/apply')->assertOk();
        $target = ClozePilotTarget::findOrFail(strtolower($input['targetId']));
        $this->assertNull(ClozePilotEligibility::availableAt($anchor->fresh(), $target));
        $this->assertFalse($pile->fresh()->is_active);
        $this->assertFalse($chapter->fresh()->is_active);
        $pile->is_active = true;
        $pile->saveOrFail();
        $chapter->is_active = true;
        $chapter->saveOrFail();
        $this->assertSame($anchor->fresh()->introduction_available_at->toJSON(), ClozePilotEligibility::availableAt($anchor->fresh(), $target)->toJSON());
    }

    public function test_partial_learning_paths_are_rejected_and_complete_paths_preserve_manual_suspension(): void
    {
        ['user' => $user, 'anchor' => $anchor, 'meaning' => $meaning, 'input' => $input] = $this->fixture();
        $group = StudyVocabVariantGroup::factory()->for($user)->create();
        $anchor->variant_group_id = $group->id;
        $anchor->saveOrFail();
        $meaning->forceFill(['variant_group_id' => $group->id, 'study_status' => CardStudyStatus::Suspended])->saveOrFail();
        $outside = Card::factory()->create(['deck_id' => $anchor->deck_id, 'variant_group_id' => $group->id]);
        $id = (string) Str::ulid();
        $this->putJson($this->url($id), ['definition' => $input, 'sameSenseConfirmed' => true])->assertUnprocessable();
        $input['recognitionCardIds'][] = $outside->id;
        $this->putJson($this->url($id), ['definition' => $input, 'sameSenseConfirmed' => true])->assertOk();
        $this->postJson($this->url($id).'/apply')->assertOk();
        $this->assertNull($anchor->fresh()->variant_group_id);
        $this->assertNull($outside->fresh()->variant_group_id);
        $this->assertSame(CardStudyStatus::Suspended, $meaning->fresh()->study_status);
    }

    public function test_duplicate_sentences_cannot_create_artificial_context_diversity(): void
    {
        ['input' => $input] = $this->fixture();
        $input['contexts'][1]['content'] = $input['contexts'][0]['content'];
        $id = (string) Str::ulid();
        $this->putJson($this->url($id), ['definition' => $input, 'sameSenseConfirmed' => true])->assertUnprocessable();
        $this->assertDatabaseCount('cloze_pilot_targets', 0);
        $this->assertDatabaseCount('cloze_pilot_contexts', 0);
    }

    private function url(string $id): string
    {
        return '/api/study/cloze-conversions/'.$id;
    }

    private function fixture(): array
    {
        Storage::fake('media');
        $user = User::factory()->create();
        $deck = Deck::factory()->for($user)->create();
        $anchor = Card::factory()->for($deck)->create(['card_type' => CardType::Cloze, 'study_status' => CardStudyStatus::Review,
            'scheduler_state' => ['stability' => 12, 'state' => 2, 'reps' => 8], 'introduced_at' => now()->subMonth(), 'due_at' => now()->addDays(3)]);
        CardReviewEvent::factory()->for($anchor)->create();
        $meaning = Card::factory()->for($deck)->create();
        $duplicate = Card::factory()->for($deck)->create(['card_type' => CardType::Cloze]);
        $audio = MediaAsset::factory()->for($user)->create(['disk' => 'media', 'mime_type' => 'audio/mpeg']);
        Storage::disk('media')->put($audio->path, 'full sentence audio');
        $content = ['sentence' => '試合を延期した。', 'blank_start' => 3, 'blank_length' => 4,
            'reading' => '試合[しあい]を 延期[えんき]した。', 'translation' => 'We postponed the game.',
            'audio_asset_id' => $audio->id, 'audio_text' => '試合を延期した。'];
        $input = ['targetId' => (string) Str::ulid(), 'productionCardId' => $anchor->id,
            'recognitionCardIds' => [$meaning->id], 'retireProductionCardIds' => [$duplicate->id],
            'label' => '延期する', 'reading' => 'えんきする', 'sense' => 'postpone', 'timeZone' => 'America/New_York',
            'roles' => [$meaning->id => 'meaning'], 'contexts' => [
                ['id' => (string) Str::ulid(), 'content' => $content],
                ['id' => (string) Str::ulid(), 'content' => [...$content, 'sentence' => '大会を延期した。',
                    'reading' => '大会[たいかい]を 延期[えんき]した。', 'audio_text' => '大会を延期した。']],
            ]];
        $this->actingAs($user);

        return compact('user', 'anchor', 'meaning', 'duplicate', 'input', 'audio');
    }
}
