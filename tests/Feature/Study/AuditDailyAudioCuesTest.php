<?php

namespace Tests\Feature\Study;

use App\Domain\Study\Models\DailyAudioPracticeTrack;
use App\Jobs\AuditDailyAudioCues;
use App\Support\Audio\JevAudioPilot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

final class AuditDailyAudioCuesTest extends TestCase
{
    use RefreshDatabase;

    public function test_shadow_audit_logs_each_suspect_pair_once_and_preserves_the_drill(): void
    {
        $pair = ['type' => 'L2', 'text' => '買えなかった。', 'translation' => "I didn't buy it."];
        $units = [['type' => 'pause'], $pair, $pair];
        $track = DailyAudioPracticeTrack::factory()->create(['script_units_json' => $units]);
        config(['journal.jev_key' => 'test', 'daily_audio.jev_cues' => true]);
        Http::fake([config('journal.jev_endpoint') => Http::response(['answers' => ['contrast' => ['noul' => .99]]])]);
        Log::spy();

        (new AuditDailyAudioCues($track->id))->handle(app(JevAudioPilot::class));

        Http::assertSentCount(1);
        Log::shouldHaveReceived('notice')->once()->with('Daily Audio translation flagged for review', [
            'track_id' => $track->id, 'unit_index' => 1,
        ]);
        self::assertEquals($units, $track->refresh()->script_units_json);
    }
}
