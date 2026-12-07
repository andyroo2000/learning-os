<?php

namespace App\Domain\Study\ClozePilot;

final class ClozeContextCycle
{
    public static function ordered(string $targetId, int $cycle, array $ids, ?string $lastId): array
    {
        usort($ids, fn (string $a, string $b): int => strcmp(
            hash('sha256', "$targetId:$cycle:$a"),
            hash('sha256', "$targetId:$cycle:$b"),
        ));
        if (count($ids) > 1 && $ids[0] === $lastId) {
            [$ids[0], $ids[1]] = [$ids[1], $ids[0]];
        }

        return $ids;
    }
}
