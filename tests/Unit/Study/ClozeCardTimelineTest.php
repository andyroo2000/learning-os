<?php

namespace Tests\Unit\Study;

use App\Domain\Study\ClozeOffline\ClozeCardTimeline;
use App\Domain\Study\ClozeOffline\ClozeScheduleTransition;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class ClozeCardTimelineTest extends TestCase
{
    public function test_late_priming_replays_later_reviews_and_preserves_a_later_manual_due_date(): void
    {
        $base = $this->baseline();
        $first = $this->event('one', '2026-12-01T12:00:00.000000Z', $base);
        $second = $this->event('two', '2026-12-04T12:00:00.000000Z', $first['after']);
        $current = [...$second['after'], 'due_at' => '2026-12-20T12:00:00.000000Z'];
        $first['qualifies'] = false;
        $result = ClozeCardTimeline::replay($base, [$first, $second], [], $current);
        $expected = ClozeScheduleTransition::review($base, 'easy', Carbon::parse($second['at']), true);
        $this->assertSame($expected['scheduler_state'], $result['state']['scheduler_state']);
        $this->assertSame($current['due_at'], $result['state']['due_at']);
        $this->assertSame($base, $result['events']['one']['after']);
        $this->assertSame($base, $result['events']['two']['before']);
    }

    public function test_manual_forget_and_suspension_survive_reconciliation(): void
    {
        $base = $this->baseline();
        $event = $this->event('one', '2026-12-01T12:00:00.000000Z', $base);
        $event['qualifies'] = false;
        $forgotten = [...$base, 'new_queue_position' => 99];
        $result = ClozeCardTimeline::replay($base, [$event], [], $forgotten);
        $this->assertSame($forgotten, $result['state']);
        $suspended = [...$event['after'], 'study_status' => 'suspended'];
        $result = ClozeCardTimeline::replay($base, [$event], [], $suspended);
        $this->assertSame('suspended', $result['state']['study_status']);
        $this->assertNull($result['state']['scheduler_state']);
    }

    private function event(string $id, string $at, array $before): array
    {
        return ['id' => $id, 'at' => $at, 'rating' => 'easy', 'cap' => true, 'qualifies' => true,
            'before' => $before, 'after' => ClozeScheduleTransition::review($before, 'easy', Carbon::parse($at), true)];
    }

    private function baseline(): array
    {
        return ['study_status' => 'new', 'new_queue_position' => 5, 'scheduler_state' => null,
            'due_at' => null, 'introduced_at' => null, 'failed_at' => null, 'last_reviewed_at' => null];
    }
}
