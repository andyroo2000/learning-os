<?php

namespace App\Domain\JournalPractice\Actions;

use App\Domain\JournalPractice\Models\PracticeOperation;
use App\Domain\JournalPractice\Support\PracticeEvents;
use App\Jobs\GenerateJournalPractice;
use Throwable;

final class PracticeDispatch
{
    public static function expire(?string $id): bool
    {
        return PracticeOperation::whereKey($id)->whereIn('status', ['queued', 'running'])
            ->where('updated_at', '<', now()->subMinutes(3))
            ->update(['status' => 'failed', 'error' => 'The tutor was interrupted. Your progress is saved. Please retry.']) > 0;
    }

    public static function send(PracticeOperation $operation, ?int $delaySeconds = null): void
    {
        try {
            if ($operation->stage === 'answer_check') {
                // The operation is committed before Submit grades it. A repeated request can claim it only once.
                app(ProcessPractice::class)->handle($operation->id, $operation->stage, $operation->repairs, $operation->attempt);

                return;
            }
            GenerateJournalPractice::dispatch($operation->id, $operation->stage, $operation->repairs, $operation->attempt)->delay($delaySeconds);
        } catch (Throwable $error) {
            self::fail($operation->id, $operation->stage, $operation->repairs, $operation->attempt);
            report($error);
        }
    }

    public static function fail(string $id, string $stage, int $repairs, int $attempt): void
    {
        $updated = PracticeOperation::whereKey($id)->where('stage', $stage)->where('repairs', $repairs)->where('attempt', $attempt)
            ->whereIn('status', ['queued', 'running'])->update(['status' => 'failed',
                'error' => 'The tutor could not finish. Your progress is saved. Please retry.']);
        if ($updated) {
            $sessionId = PracticeOperation::whereKey($id)->value('session_id');
            if ($sessionId !== null) {
                PracticeEvents::changed($sessionId);
            }
        }
    }
}
