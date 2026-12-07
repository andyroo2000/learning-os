<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\Models\StudySettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeQueueSiblingStatusTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    private const CAPABILITY = ['X-ConvoLab-Review-Capabilities' => 'rotating_cloze_online_v1'];

    public function test_review_and_lesson_queues_select_siblings_within_their_own_statuses(): void
    {
        ['production' => $production, 'recognition' => $recognition] = $this->pilot();
        $production->forceFill(['new_queue_position' => 0])->saveOrFail();
        $recognition->forceFill(['study_status' => CardStudyStatus::Review, 'introduced_at' => now()->subMonth(), 'due_at' => now()->subDay()])->saveOrFail();
        $this->postJson('/api/study/session/start', [], self::CAPABILITY)->assertOk()
            ->assertJsonCount(1, 'cards')->assertJsonPath('cards.0.syncId', $recognition->id)
            ->assertJsonPath('overview.dueCount', 1)->assertJsonPath('overview.newCount', 1);
        $this->postJson('/api/study/lessons/start', [], self::CAPABILITY)->assertOk()
            ->assertJsonCount(1, 'cards')->assertJsonPath('cards.0.syncId', $production->id)
            ->assertJsonPath('overview.dueCount', 1)->assertJsonPath('overview.newCount', 1);
        $this->assertDatabaseCount('cloze_pilot_attempts', 0);
    }

    public function test_begin_honors_the_queued_card_and_does_not_resume_a_different_sibling(): void
    {
        ['target' => $target, 'production' => $production, 'recognition' => $recognition] = $this->pilot();
        $recognition->forceFill(['study_status' => CardStudyStatus::Review, 'introduced_at' => now()->subMonth(), 'due_at' => now()->subDay()])->saveOrFail();
        $url = '/api/study/cloze-pilot/'.$target->id.'/begin';
        $first = $this->postJson($url, ['cardId' => strtoupper($recognition->id)])->assertOk();
        $first->assertJsonPath('attempt.card.syncId', $recognition->id);
        $this->postJson($url, ['cardId' => $recognition->id])->assertOk()->assertJsonPath('attempt.id', $first->json('attempt.id'));
        $this->travel(2)->days();
        $this->postJson($url, ['cardId' => $production->id])->assertOk()->assertJsonPath('attempt', null);
        $this->postJson($url, ['cardId' => $recognition->id])->assertOk()->assertJsonPath('attempt.id', $first->json('attempt.id'));
        $this->postJson($url, ['cardId' => Card::factory()->create()->id])->assertNotFound();
        $this->postJson($url, ['cardId' => 'invalid'])->assertUnprocessable();
        $this->assertDatabaseCount('cloze_pilot_attempts', 1);
    }

    public function test_unpositioned_sibling_does_not_hide_a_positioned_new_card(): void
    {
        ['production' => $production, 'recognition' => $recognition] = $this->pilot();
        $production->forceFill(['new_queue_position' => null])->saveOrFail();
        $recognition->forceFill(['new_queue_position' => 1])->saveOrFail();
        $this->postJson('/api/study/lessons/start', [], self::CAPABILITY)->assertOk()
            ->assertJsonCount(1, 'cards')->assertJsonPath('cards.0.syncId', $recognition->id)
            ->assertJsonPath('overview.newCount', 1);
    }

    public function test_disabled_lane_sibling_does_not_hide_an_enabled_new_card(): void
    {
        ['user' => $user, 'production' => $production, 'recognition' => $recognition] = $this->pilot();
        StudySettings::factory()->for($user)->create(['lesson_followup_lane_weight' => 0]);
        $production->forceFill(['new_queue_position' => 0, 'learn_soon' => true])->saveOrFail();
        $recognition->forceFill(['new_queue_position' => 1])->saveOrFail();
        $this->postJson('/api/study/lessons/start', [], self::CAPABILITY)->assertOk()
            ->assertJsonCount(1, 'cards')->assertJsonPath('cards.0.syncId', $recognition->id)
            ->assertJsonPath('overview.newCount', 1);
    }

    public function test_reserve_caps_count_each_prefetched_sibling_without_introducing_cards(): void
    {
        ['user' => $user, 'production' => $production, 'recognition' => $recognition] = $this->pilot();
        StudySettings::factory()->for($user)->create(['new_cards_per_day' => 1]);
        $production->forceFill(['new_queue_position' => 0])->saveOrFail();
        $recognition->forceFill(['new_queue_position' => 1])->saveOrFail();
        for ($index = 2; $index < 9; $index++) {
            Card::factory()->create(['deck_id' => $production->deck_id, 'new_queue_position' => $index]);
        }
        $response = $this->postJson('/api/study/offline-reserve', [], self::CAPABILITY)->assertOk()->assertJsonCount(5, 'cards');
        $ids = array_column($response->json('cards'), 'syncId');
        $this->assertContains($production->id, $ids);
        $this->assertContains($recognition->id, $ids);
        $this->assertSame(0, Card::query()->whereIn('id', $ids)->whereNotNull('introduced_at')->count());
        $this->assertDatabaseCount('cloze_pilot_attempts', 0);
    }
}
