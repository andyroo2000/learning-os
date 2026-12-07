<?php

namespace Tests\Feature\Study;

use App\Domain\Study\ClozePilot\BeginClozeActivity;
use App\Domain\Study\ClozePilot\ClozePilotAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\Support\ClozePilotRace;
use Tests\TestCase;

class ClozeActivityConcurrencyPostgresTest extends TestCase
{
    use ClozePilotFixture;

    public function test_two_devices_retrying_an_activity_record_one_exposure(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL is required for row-lock concurrency.');
        }
        ['target' => $target, 'user' => $user] = $this->pilot();
        try {
            $id = strtolower((string) Str::ulid());
            $results = ClozePilotRace::run(fn () => app(ClozePilotAccess::class)->locked(
                $user->id, $target->id,
                fn ($locked) => app(BeginClozeActivity::class)->handle($locked, $id, ['kind' => 'preview'])->id,
            ));
            $this->assertSame([$id, $id], $results);
            $this->assertSame(1, DB::table('cloze_exposure_events')->where('target_id', $target->id)->count());
            $this->assertSame(1, DB::table('cloze_pilot_attempts')->where('target_id', $target->id)->count());
        } finally {
            DB::table('users')->where('id', $user->id)->delete();
        }
    }
}
