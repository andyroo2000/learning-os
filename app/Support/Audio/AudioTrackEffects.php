<?php

namespace App\Support\Audio;

interface AudioTrackEffects
{
    /**
     * Modify the completed local track before persistence without changing its length.
     *
     * @param  list<AudioScriptUnit>  $units
     * @param  list<array{unitIndex: int, startTime: int, endTime: int}>  $timings
     * @return array<string, mixed>
     */
    public function apply(string $path, array $units, array $timings): array;
}
