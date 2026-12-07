<?php

namespace Tests\Unit\Study;

use App\Domain\Study\ClozeOffline\ClozeExposureHistory;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class ClozeExposureHistoryTest extends TestCase
{
    public function test_large_history_uses_persisted_review_window_and_exact_separation_boundary(): void
    {
        $start = Carbon::parse('2000-01-01T12:00:00Z');
        $events = collect();
        for ($index = 0; $index < 10000; $index++) {
            $at = $start->copy()->addDays($index);
            $events->push((object) ['attempt_id' => 'old-'.$index, 'card_id' => 'sibling', 'kind' => 'audio', 'practice' => false,
                'occurred_at' => $at->toJSON(), 'separation_until' => $at->copy()->addHours(24)->toJSON(), 'study_time_zone' => 'UTC']);
        }
        $history = new ClozeExposureHistory($events, collect());
        $boundary = $start->copy()->addDays(10000);
        $attempt = new ClozePilotAttempt;
        $attempt->forceFill(['id' => 'current', 'card_id' => 'production', 'shown_at' => $boundary,
            'reviewed_at' => $boundary->copy()->addMinute()]);
        for ($index = 0; $index < 100; $index++) {
            $this->assertFalse($history->primes($attempt));
        }
        $this->assertSame($boundary->copy()->subDay()->toJSON(), $history->previous($attempt)->toJSON());
        $attempt->shown_at = $boundary->copy()->subMillisecond();
        $this->assertTrue($history->primes($attempt));
        $attempt->reviewed_at = null;
        $this->assertFalse($history->primes($attempt));
        $attempt->shown_at = null;
        $this->assertNull($history->previous($attempt));
    }
}
