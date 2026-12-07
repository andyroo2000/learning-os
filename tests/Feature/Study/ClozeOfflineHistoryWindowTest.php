<?php

namespace Tests\Feature\Study;

use App\Domain\Study\ClozeOffline\ClozeOfflineLease;
use App\Domain\Study\ClozeOffline\ClozeReconciliationHistory;
use App\Domain\Study\ClozePilot\ClozeExposureEvent;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeOfflineHistoryWindowTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_old_attempts_are_not_loaded_but_prior_family_exposure_is_preserved(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $latest = null;
        $base = now()->startOfSecond();
        for ($index = 100; $index >= 20; $index--) {
            $at = $base->copy()->subDays($index);
            $latest = new ClozePilotAttempt;
            $latest->forceFill(['target_id' => $target->id, 'card_id' => $card->id, 'status' => 'preview',
                'card_snapshot' => [], 'state_fingerprint' => str_repeat('0', 64), 'shown_at' => $at,
                'reviewed_at' => $at, 'exposed_at' => $at, 'separation_until' => $at->copy()->addDay(),
                'study_time_zone' => $target->time_zone, 'practice' => false]);
            $latest->saveOrFail();
            ClozeExposureEvent::append($latest, 'preview');
        }
        $id = strtolower((string) Str::ulid());
        $this->postJson('/api/study/cloze-pilot/'.$target->id.'/offline/'.$id)->assertOk();
        $history = ClozeReconciliationHistory::load($target, ClozeOfflineLease::findOrFail($id));
        $this->assertCount(0, $history->attempts);
        $probe = new ClozePilotAttempt;
        $probe->forceFill(['id' => 'current', 'card_id' => $card->id, 'shown_at' => now(), 'reviewed_at' => now()]);
        $this->assertFalse($history->exposures->primes($probe));
        $this->assertSame($latest->exposed_at->toJSON(), $history->exposures->previous($probe)->toJSON());
        $probe->id = $latest->id;
        $this->assertSame($latest->exposed_at->copy()->subDay()->toJSON(), $history->exposures->previous($probe)->toJSON());
    }
}
