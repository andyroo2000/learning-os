<?php

namespace Tests\Feature\Study;

use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeOfflineLeaseTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_offline_preparation_freezes_bundles_without_recording_exposure(): void
    {
        ['target' => $target] = $this->pilot();
        $id = strtolower((string) Str::ulid());
        $url = '/api/study/cloze-pilot/'.$target->id.'/offline/'.$id;
        $first = $this->postJson($url)->assertOk()->assertJsonCount(3, 'lease.snapshot.contexts')->json('lease');
        $context = ClozePilotContext::query()->where('target_id', $target->id)->firstOrFail();
        $context->disabled_at = now();
        $context->saveOrFail();
        $this->travel(2)->minutes();
        $this->assertSame($first, $this->postJson($url)->assertOk()->json('lease'));
        $this->assertDatabaseCount('cloze_pilot_attempts', 0);
        $this->assertDatabaseCount('cloze_exposure_events', 0);
        $this->assertDatabaseCount('card_review_events', 0);
        $this->assertDatabaseCount('cloze_offline_leases', 1);
        $this->actingAs(User::factory()->create());
        $this->postJson($url)->assertNotFound();
    }
}
