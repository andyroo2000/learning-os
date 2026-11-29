<?php

namespace App\Domain\Study\Services;

use App\Domain\Study\Results\DailyAudioAmbienceBoundary;
use App\Domain\Study\Results\DailyAudioTrackAssemblyResult;
use App\Domain\Study\Support\DailyAudioGenerationProgress;
use App\Domain\Study\Support\DailyAudioPracticeGeneration;
use App\Domain\Study\Support\DailyAudioPracticeId;
use App\Support\Audio\AudioScriptUnit;
use App\Support\Audio\AudioTrackAssembler;
use App\Support\Audio\AudioTrackAssemblyRequest;
use InvalidArgumentException;

class DailyAudioTrackAssembler
{
    public const MAX_SCRIPT_UNITS = AudioTrackAssembler::MAX_SCRIPT_UNITS;

    public function __construct(
        private readonly FishAudioSpeechGenerator $speech,
        private readonly DailyAudioAudioProcessor $audio,
    ) {}

    /** @param iterable<int, AudioScriptUnit> $scriptUnits */
    public function assemble(
        string $practiceId,
        string $trackId,
        iterable $scriptUnits,
        ?DailyAudioGenerationProgress $progress = null,
    ): DailyAudioTrackAssemblyResult {
        $practiceId = strtolower(trim($practiceId));
        $trackId = strtolower(trim($trackId));
        if (! DailyAudioPracticeId::isValid($practiceId)
            || ! DailyAudioPracticeId::isValid($trackId)) {
            throw new InvalidArgumentException('Daily Audio assembly requires valid practice and track IDs.');
        }

        $units = collect($scriptUnits);
        $hasAmbience = $units->contains(fn ($unit): bool => $unit instanceof DailyAudioAmbienceBoundary);
        $assembler = new AudioTrackAssembler(
            new DailyAudioSpeechBatch($this->speech, $units, $progress),
            $hasAmbience ? new DailyAudioDrillAudioProcessor : $this->audio,
            $hasAmbience ? new DailyAudioAmbienceMixer : null,
        );
        $assembled = $assembler->assemble(
            $units,
            new AudioTrackAssemblyRequest(
                (string) config('daily_audio.disk'),
                DailyAudioPracticeGeneration::storagePath($practiceId, $trackId),
                'learning-os-daily-audio',
                'Daily Audio',
            ),
        );

        return new DailyAudioTrackAssemblyResult(
            storagePath: $assembled->storagePath,
            durationSeconds: $assembled->durationSeconds,
            timingData: $assembled->timingData,
            metadata: $assembled->metadata,
        );
    }
}
