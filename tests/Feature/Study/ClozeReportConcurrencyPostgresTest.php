<?php

namespace Tests\Feature\Study;

use App\Domain\Study\ClozePilot\ReportClozeContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\Support\ClozePilotRace;
use Tests\TestCase;

class ClozeReportConcurrencyPostgresTest extends TestCase
{
    use ClozePilotFixture;

    public function test_concurrent_report_retries_create_one_receipt_and_exposure(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL is required for row-lock concurrency.');
        }
        ['target' => $target, 'user' => $user] = $this->pilot();
        try {
            $attempt = $this->beginPilot($target->id);
            $id = strtolower((string) Str::ulid());
            $input = ['id' => $id, 'reportedAt' => now()->toJSON()];
            $results = ClozePilotRace::run(fn () => app(ReportClozeContext::class)->handle(
                $user->id, $target->id, $attempt['id'], $input,
            )['activityId']);
            $this->assertSame([$id, $id], $results);
            $this->assertSame(1, DB::table('cloze_exposure_events')->where('target_id', $target->id)->where('kind', 'report')->count());
            $this->assertSame(1, DB::table('cloze_report_receipts')->where('target_id', $target->id)->count());
        } finally {
            DB::table('users')->where('id', $user->id)->delete();
        }
    }
}
