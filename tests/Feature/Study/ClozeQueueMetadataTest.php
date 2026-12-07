<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Sync\CardSyncPayload;
use App\Domain\Sync\Models\SyncFeedEntry;
use App\Http\Resources\Study\StudyCardSummaryResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeQueueMetadataTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_target_identity_is_explicit_in_card_resource_and_canonical_sync(): void
    {
        ['user' => $user, 'target' => $target, 'production' => $production] = $this->pilot();
        $card = $production->fresh()->load('deck');
        $payload = CardSyncPayload::fromCard($card);
        $this->assertSame($target->id, $payload['cloze_target_id']);
        $this->assertSame('rotating_cloze_online_v1', $payload['required_review_capability']);
        $resource = StudyCardSummaryResource::make($card)->resolve();
        $this->assertSame($target->id, $resource['clozeTargetId']);
        $this->assertSame('rotating_cloze_online_v1', $resource['requiredReviewCapability']);
        $entry = SyncFeedEntry::query()->where('user_id', $user->id)->where('domain', CardSyncPayload::DOMAIN)
            ->where('resource_type', CardSyncPayload::RESOURCE_TYPE)->where('resource_id', $card->id)
            ->where('operation', 'update')->orderByDesc('checkpoint')->firstOrFail();
        $this->assertSame($target->id, $entry->payload['cloze_target_id']);
        $this->assertSame('rotating_cloze_online_v1', $entry->payload['required_review_capability']);
        $card->cloze_pilot_target_id = null;
        $this->assertArrayNotHasKey('cloze_target_id', CardSyncPayload::fromCard($card));
        $this->assertArrayNotHasKey('clozeTargetId', StudyCardSummaryResource::make($card)->resolve());
    }
}
