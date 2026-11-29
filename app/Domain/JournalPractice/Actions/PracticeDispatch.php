<?php

namespace App\Domain\JournalPractice\Actions;

use App\Domain\JournalPractice\Models\PracticeOperation;
use App\Jobs\GenerateJournalPractice;
use Throwable;

final class PracticeDispatch
{
    public static function expire(?string $id): void
    {
        PracticeOperation::whereKey($id)->whereIn('status', ['queued', 'running'])
            ->where('updated_at', '<', now()->subMinutes(3))
            ->update(['status' => 'failed', 'error' => 'The tutor was interrupted. Your progress is saved. Please retry.']);
    }

    public static function send(PracticeOperation $operation): void
    {
        try {
            GenerateJournalPractice::dispatch($operation->id, $operation->stage, $operation->repairs, $operation->attempt);
        } catch (Throwable $error) {
            self::fail($operation->id, $operation->stage, $operation->repairs, $operation->attempt);
            report($error);
        }
    }

    public static function fail(string $id, string $stage, int $repairs, int $attempt): void
    {
        PracticeOperation::whereKey($id)->where('stage', $stage)->where('repairs', $repairs)->where('attempt', $attempt)
            ->whereIn('status', ['queued', 'running'])->update(['status' => 'failed',
                'error' => 'The tutor could not finish. Your progress is saved. Please retry.']);
    }
}
