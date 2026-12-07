<?php

namespace App\Jobs;

use App\Domain\Study\ClozePilot\ClozeContextGeneration;
use App\Domain\Study\ClozePilot\ProcessClozeContextGeneration;
use App\Domain\Study\Exceptions\StudyPreviewMediaGenerationException;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

class GenerateClozeContext implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $maxExceptions = 4;

    public readonly int $retryDeadline;

    public int $timeout = 180;

    public int $uniqueFor = 240;

    public function __construct(public readonly string $generationId)
    {
        $this->retryDeadline = now()->addHours(3)->timestamp;
        $this->onQueue(ProcessStudyCardDraft::QUEUE_NAME);
    }

    public function retryUntil(): DateTimeInterface
    {
        return CarbonImmutable::createFromTimestamp($this->retryDeadline);
    }

    public function uniqueId(): string
    {
        return $this->generationId;
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('cloze-generation:'.$this->generationId))->releaseAfter(10)->expireAfter(240)];
    }

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(ProcessClozeContextGeneration $process): void
    {
        try {
            $process->handle($this->generationId);
        } catch (StudyPreviewMediaGenerationException $error) {
            if ($error->httpStatus() !== 429) {
                throw $error;
            }
            $this->release((int) ($error->responseHeaders()['Retry-After'] ?? 60));
        }
    }

    public function failed(?Throwable $exception): void
    {
        ClozeContextGeneration::query()->whereKey($this->generationId)->whereIn('status', ['queued', 'processing'])
            ->update(['status' => 'failed', 'error' => 'Generation failed. Retry or complete this example manually.']);
    }
}
