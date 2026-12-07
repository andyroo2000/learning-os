<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardSourceKind;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\Actions\SaveStudyPileAction;
use App\Domain\Study\Actions\SaveStudyPileChapterAction;
use App\Domain\Study\Models\CardIntroductionCohort;
use App\Domain\Study\Models\StudySettings;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeScopedQueueApiTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    private const CAPABILITY = ['X-ConvoLab-Review-Capabilities' => 'rotating_cloze_online_v1'];

    public function test_pile_scope_precedes_family_selection_and_counts_match(): void
    {
        ['user' => $user, 'production' => $production, 'recognition' => $recognition] = $this->pilot();
        $first = $this->pile($user->id, 'First');
        $second = $this->pile($user->id, 'Second');
        $production->forceFill(['book_pile_id' => $first->id, 'new_queue_position' => 0])->saveOrFail();
        $recognition->forceFill(['book_pile_id' => $second->id, 'new_queue_position' => 1])->saveOrFail();
        StudySettings::factory()->for($user)->create(['standard_lane_weight' => 0]);

        $this->postJson('/api/study/lessons/start', ['pileId' => strtoupper($second->id)], self::CAPABILITY)
            ->assertOk()->assertJsonCount(1, 'cards')->assertJsonPath('cards.0.syncId', $recognition->id);
        $this->getJson('/api/study/piles')->assertOk()->assertJsonPath('piles.0.ready_count', 0)->assertJsonPath('piles.1.ready_count', 0);
        $piles = $this->getJson('/api/study/piles', self::CAPABILITY)->assertOk()->json('piles');
        $this->assertSame([1, 1], array_column($piles, 'ready_count'));
        $this->assertSame([1, 1], array_column($piles, 'new_count'));
        $this->assertDatabaseCount('cloze_pilot_attempts', 0);
    }

    public function test_ready_counts_deduplicate_families_within_each_pile_and_chapter(): void
    {
        ['user' => $user, 'production' => $production, 'recognition' => $recognition, 'target' => $target, 'definition' => $definition] = $this->pilot();
        $pile = $this->pile($user->id, 'Quartet');
        $chapter = app(SaveStudyPileChapterAction::class)->handle($user->id, $pile->id, (string) Str::ulid(), ['title' => 'Lesson 1', 'is_active' => true]);
        foreach ([$production, $recognition] as $index => $card) {
            $card->forceFill(['book_pile_id' => $pile->id, 'book_chapter_id' => $chapter->id, 'new_queue_position' => $index, 'learn_soon' => true])->saveOrFail();
        }
        $this->getJson('/api/study/piles', self::CAPABILITY)->assertOk()->assertJsonPath('piles.0.ready_count', 1)
            ->assertJsonPath('piles.0.chapters.0.ready_count', 1)->assertJsonPath('learn_soon.ready_count', 1)->assertJsonPath('piles.0.new_count', 2);
        $this->postJson('/api/study/cloze-pilot/'.$target->id.'/activities/'.strtolower((string) Str::ulid()),
            ['kind' => 'preview', 'cardId' => $production->id, 'contextId' => $definition['contexts'][0]['id']])->assertOk();
        $this->getJson('/api/study/piles', self::CAPABILITY)->assertOk()->assertJsonPath('piles.0.ready_count', 0)
            ->assertJsonPath('learn_soon.ready_count', 0)->assertJsonPath('piles.0.new_count', 2);
    }

    public function test_cohort_filters_before_sibling_selection_and_preserves_source_and_delay_rules(): void
    {
        ['user' => $user, 'production' => $production, 'recognition' => $recognition] = $this->pilot();
        $cohort = $this->cohort($user->id);
        $production->forceFill(['new_queue_position' => 0])->saveOrFail();
        $recognition->forceFill(['new_queue_position' => 1, 'introduction_cohort_id' => $cohort->id])->saveOrFail();
        $inactive = app(SaveStudyPileAction::class)->handle($user->id, (string) Str::ulid(), ['title' => 'Inactive']);
        foreach ([['introduction_available_at' => now()->addDay()], ['book_pile_id' => $inactive->id]] as $extra) {
            Card::factory()->create(['deck_id' => $production->deck_id, 'introduction_cohort_id' => $cohort->id, 'new_queue_position' => 2, ...$extra]);
        }
        $url = '/api/study/introduction-cohorts/'.strtoupper($cohort->id).'/lessons/start';
        $this->postJson($url, [], self::CAPABILITY)->assertOk()->assertJsonCount(1, 'cards')->assertJsonPath('cards.0.syncId', $recognition->id);
        $this->postJson(strtolower($url))->assertOk()->assertJsonCount(0, 'cards');
        $this->assertDatabaseCount('cloze_pilot_attempts', 0);
    }

    public function test_foreign_and_invalid_cohorts_stay_hidden(): void
    {
        $this->pilot();
        $foreign = $this->cohort(User::factory()->create()->id);
        foreach ([$foreign->id, 'invalid'] as $id) {
            $this->postJson('/api/study/introduction-cohorts/'.$id.'/lessons/start', [], self::CAPABILITY)->assertNotFound();
        }
    }

    public function test_unavailable_rotating_sibling_never_masks_eligible_sibling_in_scopes_or_counts(): void
    {
        ['user' => $user, 'production' => $production, 'recognition' => $recognition] = $this->pilot();
        $pile = $this->pile($user->id, 'Quartet');
        $cohort = $this->cohort($user->id);
        $chapter = app(SaveStudyPileChapterAction::class)->handle($user->id, $pile->id, (string) Str::ulid(), ['title' => 'Inactive', 'is_active' => false]);
        foreach ([$production, $recognition] as $index => $card) {
            $card->forceFill(['book_pile_id' => $pile->id, 'introduction_cohort_id' => $cohort->id,
                'new_queue_position' => $index, 'learn_soon' => true])->saveOrFail();
        }
        foreach ([['introduction_available_at' => now()->addDay()], ['book_chapter_id' => $chapter->id], ['variant_status' => 'locked']] as $blocked) {
            $production->forceFill(['introduction_available_at' => null, 'book_chapter_id' => null, 'variant_status' => null, ...$blocked])->saveOrFail();
            foreach ([$pile->id, 'learn-soon'] as $pileId) {
                $this->postJson('/api/study/lessons/start', ['pileId' => $pileId], self::CAPABILITY)
                    ->assertOk()->assertJsonCount(1, 'cards')->assertJsonPath('cards.0.syncId', $recognition->id);
            }
            $this->postJson('/api/study/introduction-cohorts/'.$cohort->id.'/lessons/start', [], self::CAPABILITY)
                ->assertOk()->assertJsonCount(1, 'cards')->assertJsonPath('cards.0.syncId', $recognition->id);
            $this->getJson('/api/study/piles', self::CAPABILITY)->assertOk()
                ->assertJsonPath('piles.0.ready_count', 1)->assertJsonPath('piles.0.new_count', 2)
                ->assertJsonPath('learn_soon.ready_count', 1)->assertJsonPath('piles.0.chapters.0.ready_count', 0);
        }
    }

    private function pile(int $userId, string $title)
    {
        return app(SaveStudyPileAction::class)->handle($userId, (string) Str::ulid(), ['title' => $title, 'is_active' => true]);
    }

    private function cohort(int $userId): CardIntroductionCohort
    {
        $cohort = new CardIntroductionCohort;
        $cohort->forceFill(['id' => strtolower((string) Str::ulid()), 'user_id' => $userId, 'source_kind' => CardSourceKind::LessonFollowup, 'label' => 'Tutor']);
        $cohort->saveOrFail();

        return $cohort;
    }
}
