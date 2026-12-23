<?php

namespace App\Jobs;

use App\Domain\Study\ClozePilot\ProcessClozeVoiceVariant;
use App\Domain\Study\Exceptions\StudyPreviewMediaGenerationException;
use App\Support\Identifiers\CanonicalUlid;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

final class GenerateClozeVoiceVariant implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $maxExceptions = 4;

    public int $timeout = 180;

    public int $uniqueFor = 86400;

    public readonly string $variantId;

    public readonly int $retryDeadline;

    public function __construct(string $variantId)
    {
        $this->variantId = CanonicalUlid::normalize($variantId);
        $this->retryDeadline = now()->addDay()->timestamp;
        $this->onQueue(ProcessStudyCardDraft::QUEUE_NAME);
    }

    public function retryUntil(): DateTimeInterface
    {
        return CarbonImmutable::createFromTimestamp($this->retryDeadline);
    }

    public function uniqueId(): string
    {
        return $this->variantId;
    }

    public function middleware(): array
    {
        // A retry or re-dispatch after the unique lock expires still checks for a completed recording.
        return [(new WithoutOverlapping('cloze-voice:'.$this->variantId))->releaseAfter(10)->expireAfter(240)];
    }

    public function backoff(): array
    {
        return [15, 60, 300];
    }

    public function handle(ProcessClozeVoiceVariant $process): void
    {
        try {
            $process->handle($this->variantId);
        } catch (StudyPreviewMediaGenerationException $error) {
            if ($error->httpStatus() !== 429) {
                throw $error;
            }
            $this->release((int) ($error->responseHeaders()['Retry-After'] ?? 60));
        }
    }
}
