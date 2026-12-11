<?php

namespace App\Domain\JournalPractice\Actions;

use App\Domain\JournalPractice\Models\PracticeOperation;
use App\Domain\JournalPractice\Models\PracticeSession;

final class PracticeStarter
{
    // Called under the session lock after the topics are validated. Background prepares
    // never qualify the user as returning; only an actual selection on another analysis does.
    public static function warm(PracticeSession $session, array &$state): void
    {
        $topic = $state['topics'][0]['id'] ?? null;
        if ($topic === null || ! config('journal.practice_starter_enabled')) {
            return;
        }
        $previous = PracticeSession::where('user_id', $session->user_id)->whereKeyNot($session->id)->select('id');
        if (PracticeOperation::whereIn('session_id', $previous)->where('input->action', 'select')->exists()) {
            PracticeLookahead::reserve($session, $state, ['action' => 'starter', 'starterTopic' => $topic]);
        }
    }

    public static function matching(array $selectedState): ?PracticeOperation
    {
        $id = $selectedState['aheadId'] ?? null;
        if ($id === null) {
            return null;
        }
        $slot = PracticeOperation::find($id);
        if (($slot?->input['starterTopic'] ?? null) !== $selectedState['topicIds'][0]) {
            return null;
        }

        if (PracticeDispatch::expire($id)) {
            return null;
        }

        return PracticeLookahead::usable($slot) ? $slot : null;
    }
}
