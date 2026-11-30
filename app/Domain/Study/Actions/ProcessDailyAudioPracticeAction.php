<?php

namespace App\Domain\Study\Actions;

use App\Domain\Study\Models\DailyAudioPractice;
use App\Domain\Study\Models\DailyAudioPracticeTrack;
use App\Domain\Study\Results\DailyAudioCardSelectionResult;
use App\Domain\Study\Results\DailyAudioDrillGenerationResult;
use App\Domain\Study\Results\DailyAudioTrackAssemblyResult;
use App\Domain\Study\Services\DailyAudioDrillScriptGenerator;
use App\Domain\Study\Services\DailyAudioTrackAssembler;
use App\Domain\Study\Support\DailyAudioGenerationProgress;
use App\Domain\Study\Support\DailyAudioPracticeGeneration;
use App\Domain\Study\Support\DailyAudioPracticeId;
use App\Jobs\AuditDailyAudioCues;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ProcessDailyAudioPracticeAction
{
    public function __construct(
        private readonly SelectDailyAudioPracticeCardsAction $selectCards,
        private readonly BuildDailyAudioLearningAtomsAction $buildAtoms,
        private readonly DailyAudioDrillScriptGenerator $scriptGenerator,
        private readonly DailyAudioTrackAssembler $trackAssembler,
    ) {}

    public function handle(
        string $practiceId,
        ?string $generationRunId = null,
        bool $requireMatchingRun = false,
    ): void {
        $practiceId = strtolower(trim($practiceId));
        $generationRunId = $generationRunId === null ? null : strtolower(trim($generationRunId));
        if (! $this->hasValidGenerationIds($practiceId, $generationRunId)) {
            return;
        }

        $claimed = $this->claimGeneration($practiceId, $generationRunId, $requireMatchingRun);
        if ($claimed === null) {
            return;
        }

        $practice = $claimed['practice'];
        $track = $claimed['tracks']['drill'];
        $progress = new DailyAudioGenerationProgress($practice->id, $practice->generation_run_id);
        $progress->report(1);
        $selected = $this->selectCards->handle($practice->user_id);
        $atoms = $this->buildAtoms->handle($selected->cards);
        if ($atoms->isEmpty()) {
            throw new InvalidArgumentException(
                DailyAudioPracticeGeneration::NO_ELIGIBLE_CARDS_MESSAGE,
            );
        }

        $this->storeSelection(
            $practice,
            $selected,
            $generationRunId,
            $requireMatchingRun,
        );

        $l1VoiceId = (string) config('daily_audio.l1_voice_id');
        $l2VoiceId = (string) config('daily_audio.l2_voice_id');
        $generated = $this->scriptGenerator->generate(
            $atoms, $l1VoiceId, $l2VoiceId, $practice->target_duration_minutes,
        );
        $progress->report(10);
        $assembled = $this->trackAssembler->assemble($practice->id, $track->id, $generated->units, $progress);

        DB::transaction(function () use (
            $assembled, $atoms, $generated, $generationRunId, $practice, $requireMatchingRun, $track,
        ): void {
            $lockedPractice = DailyAudioPractice::query()
                ->whereKey($practice->id)
                ->when(
                    $requireMatchingRun,
                    fn ($query) => $query->where('generation_run_id', $generationRunId),
                )
                ->lockForUpdate()
                ->first();
            if ($lockedPractice === null || $lockedPractice->status !== 'generating') {
                return;
            }

            DailyAudioPracticeTrack::query()
                ->whereKey($track->id)
                ->where('practice_id', $practice->id)
                ->where('mode', 'drill')
                ->update([
                    ...$this->playbackFields($generated, $assembled, $atoms->count()),
                    'audio_url' => DailyAudioPracticeGeneration::audioUrl($practice->id, $track->id),
                ]);

            $lockedPractice->status = 'ready';
            $lockedPractice->error_message = null;
            $lockedPractice->save();
            if (config('daily_audio.jev_cues')) {
                DB::afterCommit(fn () => rescue(fn () => Bus::dispatch(new AuditDailyAudioCues($track->id))));
            }
        });
    }

    private function playbackFields(
        DailyAudioDrillGenerationResult $generated,
        DailyAudioTrackAssemblyResult $assembled,
        int $sourceCardCount,
    ): array {
        return [
            'status' => 'ready',
            'script_units_json' => $generated->scriptUnits(),
            'timing_data' => $assembled->timingData,
            'approx_duration_seconds' => $assembled->durationSeconds,
            'generation_metadata_json' => [
                'sourceCardCount' => $sourceCardCount, ...$generated->metadata, ...$assembled->metadata,
            ],
            'error_message' => null,
        ];
    }

    private function hasValidGenerationIds(string $practiceId, ?string $generationRunId): bool
    {
        if (! DailyAudioPracticeId::isValid($practiceId)) {
            return false;
        }
        if ($generationRunId === null) {
            return true;
        }

        return DailyAudioPracticeId::isValid($generationRunId);
    }

    /**
     * @return null|array{
     *     practice: DailyAudioPractice,
     *     tracks: array<string, DailyAudioPracticeTrack>
     * }
     */
    private function claimGeneration(
        string $practiceId,
        ?string $generationRunId,
        bool $requireMatchingRun,
    ): ?array {
        return DB::transaction(function () use (
            $generationRunId,
            $practiceId,
            $requireMatchingRun,
        ): ?array {
            $lockedPractice = DailyAudioPractice::query()
                ->whereKey($practiceId)
                ->when(
                    $requireMatchingRun,
                    fn ($query) => $query->where('generation_run_id', $generationRunId),
                )
                ->lockForUpdate()
                ->first();

            if ($lockedPractice === null || $lockedPractice->status !== 'generating') {
                return null;
            }

            $tracks = DailyAudioPracticeTrack::query()
                ->where('practice_id', $lockedPractice->id)
                ->whereIn('mode', ['drill'])
                ->lockForUpdate()
                ->get()
                ->keyBy('mode');

            foreach (['drill'] as $mode) {
                $track = $tracks->get($mode);
                if (! $track instanceof DailyAudioPracticeTrack) {
                    throw new InvalidArgumentException(
                        "Daily Audio Practice is missing its {$mode} track.",
                    );
                }
                $track->status = 'generating';
                $track->error_message = null;
                $track->save();
            }

            return [
                'practice' => $lockedPractice,
                'tracks' => $tracks->all(),
            ];
        });
    }

    private function storeSelection(
        DailyAudioPractice $practice,
        DailyAudioCardSelectionResult $selected,
        ?string $generationRunId,
        bool $requireMatchingRun,
    ): void {
        DailyAudioPractice::query()
            ->whereKey($practice->id)
            ->where('status', 'generating')
            ->when(
                $requireMatchingRun,
                fn ($query) => $query->where('generation_run_id', $generationRunId),
            )
            ->update([
                'source_card_ids_json' => $selected->clientCardIds(),
                'selection_summary_json' => $selected->summary,
            ]);
    }
}
