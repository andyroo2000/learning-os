<?php

namespace Tests\Feature\Study;

use App\Domain\Study\ClozePilot\BeginClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotAccess;
use App\Domain\Study\ClozePilot\CompleteClozePilotAttempt;
use Illuminate\Support\Facades\DB;
use Tests\Support\ClozePilotFixture;
use Tests\Support\ClozePilotRace;
use Tests\TestCase;

class ClozePilotConcurrencyPostgresTest extends TestCase
{
    use ClozePilotFixture;

    public function test_two_devices_share_one_attempt_and_commit_one_review(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL is required for row-lock concurrency.');
        }
        $this->assertTrue(function_exists('pcntl_fork'));
        ['target' => $target, 'user' => $user] = $this->pilot();
        try {
            $begins = ClozePilotRace::run(fn () => app(ClozePilotAccess::class)->locked(
                $user->id, $target->id,
                fn ($locked) => app(BeginClozePilotAttempt::class)->handle($locked)->id,
            ));
            $this->assertMatchesRegularExpression('/^[0-9a-hjkmnp-tv-z]{26}$/', $begins[0]);
            $this->assertSame($begins[0], $begins[1]);
            $this->actOnPilot($target->id, $begins[0], 'reveal')->assertOk();
            $grades = ClozePilotRace::run(fn () => app(ClozePilotAccess::class)->locked(
                $user->id, $target->id,
                fn ($locked) => app(CompleteClozePilotAttempt::class)->handle($locked, $begins[0], 'good')->status,
            ));
            $this->assertSame(['graded', 'graded'], $grades);
            $this->assertSame(1, DB::table('card_review_events')->where('id', $begins[0])->count());
        } finally {
            // Also exercises cascade ordering through the circular target/card membership.
            DB::table('users')->where('id', $user->id)->delete();
        }
    }
}
