<?php

namespace Tests\Unit\Domain\Study;

use App\Jobs\AuditDailyAudioCues;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class DailyAudioCueRegressionTest extends TestCase
{
    public function test_drill_generator_matches_the_last_reviewed_live_evaluation(): void
    {
        $baseline = json_decode(file_get_contents(base_path('tests/Evaluations/DailyAudio/reviewed.json')), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($baseline, [
            'enhancer_sha256' => hash_file('sha256', app_path('Domain/Study/Services/DailyAudioDrillEnhancer.php')),
            'model' => config('services.openai.daily_audio_model'),
            'effort' => config('services.openai.daily_audio_reasoning_effort'),
        ], 'Run tests/Evaluations/DailyAudio/run.php and review the generated pairs before updating reviewed.json.');
    }

    public function test_previously_queued_audits_finish_without_provider_calls(): void
    {
        Http::fake();
        (new AuditDailyAudioCues('previous-release'))->handle();
        Http::assertNothingSent();
    }
}
