<?php

namespace App\Jobs;

use App\Domain\JournalPractice\Actions\PracticeDispatch;
use App\Domain\JournalPractice\Actions\ProcessPractice;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class GenerateJournalPractice implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 85;

    public function __construct(public readonly string $operationId, public readonly string $stage, public readonly int $repairs, public readonly int $attempt)
    {
        $this->onQueue('default');
    }

    public function handle(ProcessPractice $process): void
    {
        $process->handle($this->operationId, $this->stage, $this->repairs, $this->attempt);
    }

    public function failed(?Throwable $exception): void
    {
        PracticeDispatch::fail($this->operationId, $this->stage, $this->repairs, $this->attempt);
    }
}
