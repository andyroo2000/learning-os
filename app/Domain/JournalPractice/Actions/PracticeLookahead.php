<?php

namespace App\Domain\JournalPractice\Actions;

use App\Domain\JournalPractice\Models\PracticeOperation;
use App\Domain\JournalPractice\Models\PracticeSession;
use App\Domain\JournalPractice\Support\PracticeResult;
use App\Domain\JournalPractice\Support\PracticeState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PracticeLookahead
{
    // Call under the session lock. The private slot never makes a session busy or changes its public version.
    public static function reserve(PracticeSession $session, array &$state, array $input = ['action' => 'another']): PracticeOperation
    {
        $id = (string) Str::uuid();
        $operation = new PracticeOperation;
        $operation->forceFill(['id' => $id, 'session_id' => $session->id, 'stage' => 'lesson',
            'input' => [...$input, 'lookahead' => true], 'status' => 'queued', 'repairs' => 0, 'attempt' => 1])->save();
        $state['aheadId'] = $id;
        // Give a learner who selects immediately a chance to replace a speculative guess.
        $delay = $input['action'] === 'starter' ? 3 : null;
        DB::afterCommit(fn () => PracticeDispatch::send($operation, $delay));

        return $operation;
    }

    public static function refill(PracticeSession $session, array &$state): void
    {
        if (isset($state['aheadId']) || PracticeState::isFull($state, 1)) {
            return;
        }
        if (in_array($state['phase'], ['explanation', 'exercise', 'feedback'], true)) {
            self::reserve($session, $state);
        }
    }

    public static function discard(array &$state): void
    {
        if (isset($state['aheadId'])) {
            PracticeOperation::whereKey($state['aheadId'])->whereIn('status', ['queued', 'running'])->update(['status' => 'cancelled']);
            unset($state['aheadId']);
        }
    }

    public static function usable(?PracticeOperation $ahead): bool
    {
        return match ($ahead?->status) {
            'queued', 'running' => true,
            'done' => isset($ahead->draft['lesson']['exercise']),
            default => false,
        };
    }

    public static function advance(PracticeSession $session, array $state): void
    {
        if (PracticeState::isFull($state, 1)) {
            self::discard($state);
            $session->forceFill(['state' => $state, 'version' => $session->version + 1, 'pending_id' => null])->save();

            return;
        }
        $ahead = PracticeOperation::find($state['aheadId'] ?? null);
        if (! self::usable($ahead)) {
            $ahead = self::reserve($session, $state);
        }
        self::consume($session, $state, $ahead);
    }

    public static function consume(PracticeSession $session, array $state, PracticeOperation $ahead): void
    {
        unset($state['aheadId']);
        $pending = $ahead->id;
        if ($ahead->status === 'done') {
            $state = PracticeResult::lesson($state, $ahead->draft['lesson'], $ahead->input['action'] ?? 'another');
            self::refill($session, $state);
            $pending = null;
        }
        $session->forceFill(['state' => $state, 'version' => $session->version + 1, 'pending_id' => $pending])->save();
    }
}
