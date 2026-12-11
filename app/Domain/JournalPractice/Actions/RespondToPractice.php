<?php

namespace App\Domain\JournalPractice\Actions;

use App\Domain\JournalPractice\Models\PracticeOperation;
use App\Domain\JournalPractice\Models\PracticeSession;
use App\Domain\JournalPractice\Support\PracticeInput;
use App\Domain\JournalPractice\Support\PracticeState;
use App\Domain\JournalPractice\Support\ReviewedAnswer;
use Illuminate\Support\Facades\DB;

final class RespondToPractice
{
    public function handle(PracticeSession $session, array $input): PracticeSession
    {
        $input = PracticeInput::validate($input);
        $operation = DB::transaction(function () use ($session, $input): ?PracticeOperation {
            $locked = PracticeSession::lockForUpdate()->findOrFail($session->id);
            abort_if($locked->entry === null, 404);
            $existing = PracticeOperation::find($input['requestId']);
            if ($existing !== null) {
                abort_unless($existing->session_id === $locked->id, 404);

                return $this->retry($locked, $existing, $input);
            }
            abort_unless($locked->version === $input['expectedVersion'] && $locked->pending_id === null, 409, 'Practice changed or the tutor is responding. Reload to continue.');
            PracticeState::guard($locked->state, $input['action']);

            return $this->apply($locked, $input);
        });
        if ($operation?->status === 'queued') {
            PracticeDispatch::send($operation);
        }

        return $session->fresh();
    }

    private function apply(PracticeSession $session, array $input): PracticeOperation
    {
        $state = PracticeState::local($session->state, $input);
        $action = $input['action'];
        $matched = $action === 'answer' && ReviewedAnswer::matches($state['lesson']['exercise'], $input['text']);
        $starter = $action === 'select' ? PracticeStarter::matching($state) : null;
        $stage = $matched || $starter !== null ? null : PracticeState::stage($state, $action);
        $operation = new PracticeOperation;
        $operation->forceFill(['id' => $input['requestId'], 'session_id' => $session->id, 'input' => $input,
            'stage' => $stage ?? 'local', 'status' => $stage === null ? 'done' : 'queued', 'repairs' => 0, 'attempt' => 1])->save();
        if ($starter !== null) {
            PracticeLookahead::consume($session, $state, $starter);

            // A queued match is now foreground work. The worker claims either copy only once.
            return $starter;
        }
        if ($matched || $action === 'another') {
            PracticeLookahead::advance($session, $matched ? ReviewedAnswer::acknowledge($state, $input) : $state);

            return $operation;
        }
        if (in_array($action, ['next', 'finish', 'restart', 'select'], true)) {
            PracticeLookahead::discard($state);
        }
        if ($action === 'ready') {
            PracticeLookahead::refill($session, $state);
        }
        $session->forceFill(['state' => $state, 'version' => $session->version + 1,
            'pending_id' => $stage === null ? null : $operation->id])->save();

        return $operation;
    }

    private function retry(PracticeSession $session, PracticeOperation $operation, array $input): PracticeOperation
    {
        abort_unless($operation->input === $input, 409, 'This request ID belongs to a different response.');
        if ($operation->status === 'failed' && $session->pending_id === $operation->id) {
            $this->requeue($operation);
        }

        return $operation;
    }

    public function retryPending(PracticeSession $session): PracticeSession
    {
        $operation = DB::transaction(function () use ($session): ?PracticeOperation {
            $locked = PracticeSession::lockForUpdate()->findOrFail($session->id);
            abort_if($locked->entry === null, 404);
            PracticeDispatch::expire($locked->pending_id);
            $operation = PracticeOperation::find($locked->pending_id);
            if ($operation?->status === 'failed') {
                $this->requeue($operation);
            }

            return $operation;
        });
        if ($operation?->status === 'queued') {
            PracticeDispatch::send($operation);
        }

        return $session->fresh();
    }

    private function requeue(PracticeOperation $operation): void
    {
        // A rejected lesson must be regenerated, not sent back to the reviewer unchanged.
        if ($operation->stage === 'review') {
            $operation->stage = 'lesson';
            $operation->repairs = 0;
            $operation->draft = null;
        }
        $operation->forceFill(['status' => 'queued', 'error' => null, 'attempt' => $operation->attempt + 1])->save();
    }
}
