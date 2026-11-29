<?php

namespace App\Domain\JournalPractice\Support;

final class PracticeResult
{
    public static function topics(array $state, array $topics): array
    {
        return [...$state, 'topics' => $topics, 'topicsReady' => true];
    }

    public static function lesson(array $state, array $lesson, string $action): array
    {
        if ($action === 'another') {
            $state['priorExercises'][] = $state['lesson']['exercise'];
            $state['priorExercises'] = array_slice($state['priorExercises'], -8);
            $state['lesson']['exercise'] = $lesson['exercise'];

            return PracticeState::question($state);
        }

        return [...$state, 'lesson' => $lesson, 'phase' => 'explanation'];
    }

    public static function feedback(array $state, array $input, array $feedback): array
    {
        $state['turns'][] = ['id' => $input['requestId'].'-answer', 'role' => 'learner', 'kind' => $feedback['kind'],
            'text' => $input['text'], 'blocks' => [], 'segments' => $feedback['segments']];
        $state['turns'][] = ['id' => $input['requestId'].'-tutor', 'role' => 'tutor', 'kind' => 'feedback',
            'text' => $feedback['message'], 'blocks' => $feedback['examples'], 'segments' => []];
        if ($feedback['kind'] === 'answer') {
            $state['phase'] = 'feedback';
        }

        return $state;
    }
}
