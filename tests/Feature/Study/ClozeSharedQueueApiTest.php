<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Models\Card;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeSharedQueueApiTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    private const CAPABILITY = ['X-ConvoLab-Review-Capabilities' => 'rotating_cloze_online_v1'];

    public function test_review_queue_and_overview_agree_and_old_clients_remain_protected(): void
    {
        $this->travelTo(now()->startOfSecond());
        ['target' => $target, 'production' => $production, 'recognition' => $recognition] = $this->pilot();
        foreach ([$production, $recognition] as $card) {
            $card->forceFill(['study_status' => CardStudyStatus::Review, 'introduced_at' => now()->subMonth(), 'due_at' => now()->subDay()])->saveOrFail();
        }
        $this->postJson('/api/study/session/start')->assertOk()->assertJsonCount(0, 'cards');
        $this->postJson('/api/study/session/start', [], self::CAPABILITY)->assertOk()
            ->assertJsonCount(1, 'cards')->assertJsonPath('cards.0.clozeTargetId', $target->id)
            ->assertJsonPath('cards.0.syncId', $production->id)->assertJsonPath('overview.dueCount', 1);
        $this->getJson('/api/study/overview', self::CAPABILITY)->assertOk()->assertJsonPath('dueCount', 1)
            ->assertJsonPath('nextDueAt', now()->subDay()->toJSON());
        $attempt = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'good')->assertOk();
        $this->postJson('/api/study/session/start', [], self::CAPABILITY)->assertOk()->assertJsonCount(0, 'cards')
            ->assertJsonPath('overview.dueCount', 0);
    }

    public function test_new_cloze_uses_the_existing_shared_lesson_batch(): void
    {
        ['production' => $production] = $this->pilot();
        $production->forceFill(['new_queue_position' => 0])->saveOrFail();
        for ($index = 1; $index <= 8; $index++) {
            Card::factory()->create(['deck_id' => $production->deck_id, 'new_queue_position' => $index]);
        }
        $response = $this->postJson('/api/study/lessons/start', ['timeZone' => 'Asia/Tokyo'], self::CAPABILITY)->assertOk();
        $response->assertJsonCount(5, 'cards')->assertJsonPath('overview.newCount', 9);
        $this->assertContains($production->id, array_column($response->json('cards'), 'syncId'));
        $this->assertNull($production->fresh()->introduced_at);
        $this->assertDatabaseCount('cloze_pilot_attempts', 0);
    }

    public function test_offline_reserve_includes_a_future_due_cloze_without_marking_exposure(): void
    {
        ['production' => $production] = $this->pilot();
        $production->forceFill(['study_status' => CardStudyStatus::Review, 'introduced_at' => now()->subMonth(), 'due_at' => now()->addDays(3)])->saveOrFail();
        $this->postJson('/api/study/session/start', [], self::CAPABILITY)->assertOk()->assertJsonCount(0, 'cards');
        $response = $this->postJson('/api/study/offline-reserve', [], self::CAPABILITY)->assertOk();
        $this->assertContains($production->id, array_column($response->json('cards'), 'syncId'));
        $this->assertDatabaseCount('cloze_pilot_attempts', 0);
    }
}
