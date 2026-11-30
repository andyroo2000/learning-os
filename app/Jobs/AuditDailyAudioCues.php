<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Consume audit jobs queued by releases before background auditing was retired. */
final class AuditDailyAudioCues implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $trackId) {}

    public function handle(): void {}
}
