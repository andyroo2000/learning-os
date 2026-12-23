<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Study\Support\StudyCardGenerationDefaults;
use App\Jobs\GenerateClozeVoiceVariant;

final class PrepareClozeVoices
{
    public function resume(ClozePilotContext $context): void
    {
        $base = ClozeVoiceVariant::baseAudioId($context);
        if ($base !== null && ClozeVoiceVariant::query()->where('context_id', $context->id)
            ->where('base_audio_id', $base)->whereNull('media_asset_id')->exists()) {
            $this->schedule($context, retryMissing: true);
        }
    }

    // Called under the owner lock. Interleave batches so each sentence gets a
    // second speaker before any sentence needs its third.
    public function schedule(ClozePilotContext $context, int $offset = 0, int $stride = 1, bool $retryMissing = false): int
    {
        $base = ClozeVoiceVariant::baseAudioId($context);
        $speaker = $context->published_content['voice_id'] ?? null;
        if ($context->disabled_at !== null || $context->removed_at !== null) {
            return 0;
        }
        if ($base === null || ! in_array($speaker, StudyCardGenerationDefaults::VOICE_IDS, true)) {
            return 0;
        }
        $existing = ClozeVoiceVariant::query()->where('context_id', $context->id)->where('base_audio_id', $base)
            ->get()->keyBy('voice_id');
        $queued = 0;
        foreach ($this->others($speaker) as $voice) {
            $variant = $existing->get($voice);
            if ($variant !== null && ! $this->needsRetry($variant, $retryMissing)) {
                continue;
            }
            $variant ??= $this->create($context, $base, $voice);
            GenerateClozeVoiceVariant::dispatch($variant->id)
                ->delay(now()->addSeconds(8 * ($offset + $queued * $stride)))->afterCommit();
            $queued++;
        }

        return $queued;
    }

    private function others(string $speaker): array
    {
        $voices = array_diff(StudyCardGenerationDefaults::VOICE_IDS, [$speaker]);
        shuffle($voices);

        return $voices;
    }

    private function needsRetry(ClozeVoiceVariant $variant, bool $retryMissing): bool
    {
        return $retryMissing && $variant->media_asset_id === null;
    }

    private function create(ClozePilotContext $context, string $base, string $voice): ClozeVoiceVariant
    {
        $variant = new ClozeVoiceVariant;
        $variant->forceFill(['context_id' => $context->id, 'base_audio_id' => $base, 'voice_id' => $voice])->saveOrFail();

        return $variant;
    }
}
