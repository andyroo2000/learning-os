<?php

namespace Tests\Unit\Study;

use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozeSuccessRun;
use PHPUnit\Framework\TestCase;

class ClozeSuccessRunTest extends TestCase
{
    public function test_summary_keeps_first_qualifying_context_per_day_and_ignores_invalid_evidence(): void
    {
        $run = new ClozeSuccessRun;
        $run->accept($this->attempt('2026-12-01', 'a'));
        $run->accept($this->attempt('2026-12-01', 'b'));
        $run->accept($this->attempt('2026-12-02', 'b', ['practice' => true]));
        $run->accept($this->attempt('2026-12-03', 'b', ['primed' => true]));
        $run->accept($this->attempt('2026-12-04', 'b', ['same_day_relearning' => true]));
        $run->accept($this->attempt('2026-12-05', 'b'), false);
        $run->accept($this->attempt('2026-12-06', 'b'));
        $this->assertSame(['dayCount' => 2, 'contextIds' => ['a', 'b'],
            'firstReviewedAt' => '2026-12-01T12:00:00.000000Z', 'lastReviewedAt' => '2026-12-06T12:00:00.000000Z',
            'lastStudyDay' => '2026-12-06'], $run->snapshot());
        $this->assertTrue($run->diverse());
        $this->assertFalse($run->productionReady());
        $run->accept($this->attempt('2026-12-08', 'a'));
        $this->assertTrue($run->productionReady());
    }

    public function test_lapse_resets_run_but_preserves_first_success_unlock(): void
    {
        $run = new ClozeSuccessRun;
        $empty = $run->snapshot();
        $run->accept($this->attempt('2026-12-01', 'a'));
        $run->accept($this->attempt('2026-12-02', 'b', ['grade' => 'again']));
        $this->assertSame($empty, $run->snapshot());
        $this->assertTrue($run->hasSuccess);
        $this->assertFalse($run->diverse());
    }

    private function attempt(string $day, string $context, array $extra = []): ClozePilotAttempt
    {
        return (new ClozePilotAttempt)->forceFill([...['study_day' => $day, 'context_id' => $context,
            'grade' => 'good', 'reviewed_at' => $day.'T12:00:00Z', 'practice' => false, 'primed' => false,
            'same_day_relearning' => false], ...$extra]);
    }
}
