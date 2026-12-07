<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Sync\CardSyncPayload;
use App\Domain\Reviews\Models\CardReviewEvent;
use App\Domain\Study\Actions\StartStudyLessonAction;
use App\Domain\Study\Actions\StartStudySessionAction;
use App\Domain\Study\ClozePilot\EnrollClozePilot;
use App\Domain\Sync\Models\SyncFeedEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozePilotIsolationTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_enrollment_is_idempotent_and_pilot_cards_are_excluded_from_legacy_queues(): void
    {
        ['target' => $target, 'definition' => $definition, 'user' => $user] = $this->pilot();
        $this->assertSame($target->id, app(EnrollClozePilot::class)->handle($user->id, $definition)->id);
        $this->assertDatabaseCount('cloze_pilot_contexts', 3);
        $this->assertCount(0, app(StartStudyLessonAction::class)->handle(userId: $user->id)->cards);
        $this->assertCount(0, app(StartStudySessionAction::class)->handle(userId: $user->id)->cards);
        $this->getJson('/api/study/cloze-pilot')->assertOk()->assertJsonCount(1, 'targets');
    }

    public function test_legacy_single_and_batch_reviews_cannot_advance_pilot_cards(): void
    {
        ['production' => $card] = $this->pilot();
        $this->postJson('/api/study/reviews', ['cardId' => $card->id, 'grade' => 'good'])
            ->assertConflict()->assertJsonPath('reason', 'upgrade_required');
        $this->postJson('/api/card-review-events/batch', ['events' => [[
            'card_id' => $card->id, 'rating' => 'good', 'reviewed_at' => now()->toJSON(),
            'id' => strtolower((string) Str::ulid()), 'client_event_id' => 'pilot-bypass',
            'device_id' => 'test-device', 'client_created_at' => now()->toJSON(),
        ]]])->assertConflict()->assertJsonPath('reason', 'upgrade_required');
        $this->assertSame(0, CardReviewEvent::query()->count());
        $this->assertNull($card->fresh()->introduced_at);
    }

    public function test_disabled_pilot_and_other_users_cannot_access_targets_or_attempts(): void
    {
        ['target' => $target] = $this->pilot();
        $attempt = $this->beginPilot($target->id);
        $this->actingAs(User::factory()->create());
        $this->postJson('/api/study/cloze-pilot/'.$target->id.'/begin')->assertNotFound();
        $this->actOnPilot($target->id, $attempt['id'], 'report')->assertNotFound();
        $this->getJson('/api/study/cloze-pilot')->assertOk()->assertJsonCount(0, 'targets');
        config(['cloze-pilot.enabled' => false]);
        $this->getJson('/api/study/cloze-pilot')->assertNotFound();
    }

    public function test_capability_and_sync_contracts_are_explicit_without_duplicate_enrollment_writes(): void
    {
        ['production' => $production, 'recognition' => $recognition, 'user' => $user, 'definition' => $definition] = $this->pilot();
        $entries = SyncFeedEntry::query()->get();
        $this->assertCount(2, $entries);
        foreach ([$production, $recognition] as $card) {
            $card = $card->fresh();
            $entry = $entries->firstWhere('resource_id', $card->id);
            $this->assertSame($user->id, $entry->user_id);
            $this->assertSame('update', $entry->operation->value);
            $this->assertEquals(CardSyncPayload::fromCard($card), $entry->payload);
            $this->getJson('/api/cards/'.$card->id)->assertOk()->assertJsonPath('data.required_review_capability', 'rotating_cloze_online_v1');
        }
        $attempt = $this->beginPilot($definition['id']);
        $this->assertSame('rotating_cloze_online_v1', $attempt['card']['requiredReviewCapability']);
        app(EnrollClozePilot::class)->handle($user->id, $definition);
        $this->assertDatabaseCount('sync_feed_entries', 2);
    }
}
