<?php

namespace App\Domain\Study\ClozeOffline;

use Illuminate\Support\Carbon;

final class ClozeCardTimeline
{
    public static function replay(array $baseline, array $original, array $incoming, array $current): array
    {
        $old = self::ordered($original);
        $changes = self::manualPatches($baseline, $old, $current);
        $events = self::ordered([...$original, ...$incoming]);
        $state = $baseline;
        $replayed = [];
        foreach ($events as $event) {
            $state = [...$state, ...($changes['events'][$event['id']] ?? [])];
            $before = $state;
            if ($event['qualifies']) {
                $state = ClozeScheduleTransition::review($state, $event['rating'], Carbon::parse($event['at']), $event['cap']);
            }
            $replayed[$event['id']] = [...$event, 'before' => $before, 'after' => $state];
        }

        return ['events' => $replayed, 'state' => [...$state, ...$changes['current']],
            'hasManualChanges' => $changes['hasChanges']];
    }

    private static function ordered(array $events): array
    {
        usort($events, fn (array $left, array $right): int => [$left['at'], $left['id']] <=> [$right['at'], $right['id']]);

        return $events;
    }

    private static function manualPatches(array $baseline, array $events, array $current): array
    {
        $previous = $baseline;
        $patches = [];
        $hasChanges = false;
        foreach ($events as $event) {
            $patch = ClozeScheduleTransition::manualChanges($previous, $event['before']);
            $patches[$event['id']] = $patch;
            $hasChanges = $hasChanges || $patch !== [];
            $previous = $event['after'];
        }
        $currentPatch = ClozeScheduleTransition::manualChanges($previous, $current);

        return ['events' => $patches, 'current' => $currentPatch, 'hasChanges' => $hasChanges || $currentPatch !== []];
    }
}
