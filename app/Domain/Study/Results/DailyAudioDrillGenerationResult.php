<?php

namespace App\Domain\Study\Results;

use App\Support\Audio\AudioCueUnit;
use Illuminate\Support\Collection;

final readonly class DailyAudioDrillGenerationResult
{
    /**
     * @param  Collection<int, DailyAudioScriptUnit|AudioCueUnit|DailyAudioAmbienceBoundary>  $units
     * @param  array{
     *     enhancedAtomCount: int,
     *     generatedPromptCount: int,
     *     fallbackPromptCount: int,
     *     missingCueCount: int,
     *     totalPromptCount: int,
     *     unitCount: int,
     *     l2UnitCount: int,
     *     l2UnitsWithReadingCount: int,
     *     l2UnitsMissingReadingCount: int,
     *     targetDurationMinutes: int,
     *     availablePromptCount: int,
     *     estimatedDurationSeconds: int,
     *     durationContentExhausted: bool
     * }  $metadata
     */
    public function __construct(
        public Collection $units,
        public array $metadata,
    ) {}

    /**
     * @return list<array<string, float|string>>
     */
    public function scriptUnits(): array
    {
        return $this->units
            ->map(fn (DailyAudioScriptUnit|AudioCueUnit|DailyAudioAmbienceBoundary $unit): array => $unit->toArray())
            ->values()
            ->all();
    }
}
