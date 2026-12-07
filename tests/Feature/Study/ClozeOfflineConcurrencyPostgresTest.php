<?php

namespace Tests\Feature\Study;

use App\Domain\Study\ClozeOffline\CreateClozeOfflineLease;
use App\Domain\Study\ClozeOffline\SyncClozeOfflineEvent;
use App\Domain\Study\ClozePilot\ClozePilotAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\Support\ClozePilotRace;
use Tests\TestCase;

class ClozeOfflineConcurrencyPostgresTest extends TestCase
{
    use ClozePilotFixture;

    public function test_concurrent_retries_commit_one_offline_receipt_and_exposure(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL is required for row-lock concurrency.');
        }
        ['target' => $target, 'user' => $user, 'production' => $card] = $this->pilot();
        try {
            $lease = app(ClozePilotAccess::class)->locked($user->id, $target->id,
                fn ($locked) => app(CreateClozeOfflineLease::class)->handle($locked, (string) Str::ulid()));
            $attempt = strtolower((string) Str::ulid());
            $input = ['id' => strtolower((string) Str::ulid()), 'attemptId' => $attempt,
                'cardId' => $card->id, 'kind' => 'audio', 'shownAt' => now()->toJSON(), 'timeZone' => 'America/New_York'];
            $results = ClozePilotRace::run(fn () => app(ClozePilotAccess::class)->locked($user->id, $target->id,
                fn ($locked) => app(SyncClozeOfflineEvent::class)->handle($lease, $locked, $input)['attemptId']));
            $this->assertSame([$attempt, $attempt], $results);
            $this->assertSame(1, DB::table('cloze_exposure_events')->where('target_id', $target->id)->count());
            $this->assertSame(1, DB::table('cloze_offline_receipts')->where('lease_id', $lease->id)->count());
        } finally {
            DB::table('users')->where('id', $user->id)->delete();
        }
    }
}
