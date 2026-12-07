<?php

namespace Tests\Unit\Study;

use App\Domain\Study\ClozeOffline\ClozeScheduleTransition;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class ClozeScheduleTransitionTest extends TestCase
{
    public function test_manual_drift_ignores_key_order_but_preserves_scalar_types(): void
    {
        $before = ['scheduler_state' => ['reps' => 1, 'difficulty' => 2.5]];
        $ordered = ['scheduler_state' => ['difficulty' => 2.5, 'reps' => 1]];
        $this->assertSame([], ClozeScheduleTransition::manualChanges($before, $ordered));
        $changed = ['scheduler_state' => ['reps' => '1', 'difficulty' => 2.5]];
        $this->assertSame($changed, ClozeScheduleTransition::manualChanges($before, $changed));
    }

    public function test_replay_preserves_manual_due_changes_without_restoring_a_primed_schedule(): void
    {
        $before = ['study_status' => 'new', 'new_queue_position' => 5, 'scheduler_state' => null,
            'due_at' => null, 'introduced_at' => null, 'failed_at' => null, 'last_reviewed_at' => null];
        $after = ClozeScheduleTransition::review($before, 'easy', Carbon::parse('2026-12-07T12:00:00Z'), true);
        $manual = [...$after, 'due_at' => '2026-12-20T12:00:00.000000Z'];
        $changes = ClozeScheduleTransition::manualChanges($after, $manual);
        $corrected = [...$before, ...$changes];
        $this->assertSame(['due_at' => $manual['due_at']], $changes);
        $this->assertNull($corrected['scheduler_state']);
        $this->assertSame('new', $corrected['study_status']);
        $this->assertSame($manual['due_at'], $corrected['due_at']);
    }

    public function test_recorded_state_reconstructs_the_same_canonical_transition(): void
    {
        $before = ['study_status' => 'new', 'new_queue_position' => 5, 'scheduler_state' => null,
            'due_at' => null, 'introduced_at' => null, 'failed_at' => null, 'last_reviewed_at' => null];
        $at = Carbon::parse('2026-12-07T12:00:00Z');
        $after = ClozeScheduleTransition::review($before, 'easy', $at, true);
        $this->assertSame($after, ClozeScheduleTransition::recordedAfter($before, $after['scheduler_state'], 'easy', $at));
        $this->assertLessThanOrEqual($at->copy()->addDays(7), Carbon::parse($after['due_at']));
    }
}
