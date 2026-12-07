<?php

namespace Tests\Feature\Study;

use App\Domain\Study\ClozePilot\RecordClozePlayback;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\Support\ClozePilotRace;
use Tests\TestCase;

class ClozePlaybackConcurrencyPostgresTest extends TestCase
{
    use ClozePilotFixture;

    public function test_two_devices_retrying_playback_record_one_audio_exposure(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL is required for row-lock concurrency.');
        }
        ['target' => $target, 'user' => $user] = $this->pilot();
        try {
            $attempt = $this->beginPilot($target->id);
            $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
            $id = strtolower((string) Str::ulid());
            $input = ['id' => $id, 'surface' => 'answer', 'playedAt' => now()->toJSON()];
            $results = ClozePilotRace::run(fn () => app(RecordClozePlayback::class)->handle(
                $user->id, $target->id, $attempt['id'], $input,
            )['activityId']);
            $this->assertSame([$id, $id], $results);
            $this->assertSame(1, DB::table('cloze_exposure_events')->where('target_id', $target->id)->where('kind', 'answer_audio')->count());
            $this->assertSame(1, DB::table('cloze_playback_receipts')->where('target_id', $target->id)->count());
        } finally {
            DB::table('users')->where('id', $user->id)->delete();
        }
    }
}
