<?php

namespace App\Jobs;

use App\Domain\Study\ClozePilot\ClozeVoiceRecording;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class DiscardClozeVoiceRecording implements ShouldQueue
{
    use Queueable;

    // Allow for the generation lock's full four-minute lifetime at ten seconds per release.
    public int $tries = 36;

    public int $maxExceptions = 4;

    public function __construct(
        public readonly string $variantId,
        public readonly string $mediaId,
    ) {
        $this->onQueue(ProcessStudyCardDraft::QUEUE_NAME);
    }

    public function middleware(): array
    {
        return [GenerateClozeVoiceVariant::overlapGuard($this->variantId)];
    }

    public function handle(ClozeVoiceRecording $recording): void
    {
        $recording->abandon($this->variantId, $this->mediaId);
    }
}
