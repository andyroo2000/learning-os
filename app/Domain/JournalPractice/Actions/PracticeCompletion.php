<?php

namespace App\Domain\JournalPractice\Actions;

use App\Domain\JournalPractice\Models\PracticeOperation;
use App\Domain\JournalPractice\Models\PracticeSession;
use App\Domain\JournalPractice\Support\PracticeResult;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class PracticeCompletion
{
    public function handle(PracticeOperation $operation, array $output): ?PracticeOperation
    {
        return DB::transaction(function () use ($operation, $output): ?PracticeOperation {
            $session = PracticeSession::lockForUpdate()->find($operation->session_id);
            $current = PracticeOperation::find($operation->id);
            if (! $this->owns($session, $current, $operation)) {
                return null;
            }
            if ($current->stage === 'lesson') {
                return $this->queue($current, 'review', ['lesson' => $output]);
            }
            if ($current->stage === 'review' && ! $output['approved']) {
                if ($current->repairs >= 1) {
                    throw new RuntimeException('The generated lesson did not pass its quality review.');
                }
                $current->repairs++;

                return $this->queue($current, 'lesson', [...$current->draft, 'issues' => $output['issues']]);
            }
            $this->publish($session, $current, $output);

            return null;
        });
    }

    private function publish(PracticeSession $session, PracticeOperation $current, array $output): void
    {
        $current->forceFill(['status' => 'done', 'error' => null])->save();
        if (($session->state['aheadId'] ?? null) === $current->id) {
            return;
        }
        $state = $this->state($session->state, $current, $output);
        if ($state['phase'] === 'exercise' && ! isset($state['aheadId'])) {
            PracticeLookahead::reserve($session, $state);
        }
        $session->forceFill(['state' => $state, 'version' => $session->version + 1, 'pending_id' => null])->save();
    }

    private function owns(?PracticeSession $session, ?PracticeOperation $current, PracticeOperation $attempt): bool
    {
        return $session !== null && $session->entry !== null && in_array($attempt->id, [$session->pending_id, $session->state['aheadId'] ?? null], true)
            && $current?->status === 'running' && $current->stage === $attempt->stage && $current->repairs === $attempt->repairs && $current->attempt === $attempt->attempt;
    }

    private function queue(PracticeOperation $operation, string $stage, array $draft): PracticeOperation
    {
        $operation->forceFill(['stage' => $stage, 'status' => 'queued', 'draft' => $draft])->save();

        return $operation;
    }

    private function state(array $state, PracticeOperation $operation, array $output): array
    {
        return match ($operation->stage) {
            'topics' => PracticeResult::topics($state, $output),
            'review' => PracticeResult::lesson($state, $operation->draft['lesson'], $operation->input['action']),
            'feedback', 'message' => PracticeResult::feedback($state, $operation->input, $output),
        };
    }
}
