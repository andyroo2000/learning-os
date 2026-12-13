<?php

namespace App\Domain\JournalPractice\Support;

final class PracticeState
{
    public static function initial(): array
    {
        return ['phase' => 'topics', 'topics' => [], 'topicIds' => [], 'topicIndex' => 0,
            'lesson' => null, 'turns' => [], 'priorExercises' => [], 'topicsReady' => false];
    }

    public static function topic(array $state): ?array
    {
        $id = $state['topicIds'][$state['topicIndex']] ?? null;

        return collect($state['topics'])->firstWhere('id', $id);
    }

    public static function isFull(array $state, int $additionalTurns = 0): bool
    {
        return count($state['turns']) + $additionalTurns >= 160;
    }

    public static function guard(array $state, string $action): void
    {
        $allowed = match ($state['phase']) {
            'topics' => $state['topicsReady'] ? ['select'] : [],
            'explanation' => ['ready', 'message', 'finish'],
            'exercise' => ['answer', 'message', 'finish'],
            'feedback' => ['answer', 'another', 'next', 'message', 'finish'],
            'complete' => ['restart'],
        };
        if ($state['phase'] === 'exercise' && in_array('correct', array_column($state['turns'], 'kind'), true)) {
            $allowed[] = 'next';
        }
        abort_unless(in_array($action, $allowed, true), 409, 'This practice step changed. Reload it to continue.');
        // A revision needs space for both the attempt and the tutor's response.
        $reserve = $action === 'another' || ($action === 'answer' && $state['phase'] === 'feedback');
        abort_if(self::isFull($state, $reserve ? 1 : 0) && in_array($action, ['answer', 'message', 'another'], true), 422, 'This session is full. Finish for now and practice again.');
    }

    public static function local(array $state, array $input): array
    {
        return match ($input['action']) {
            'select' => self::select($state, $input['topicIds']),
            'ready' => self::question($state),
            'next' => self::next($state),
            'finish' => [...$state, 'phase' => 'complete'],
            'restart' => [...self::initial(), 'topics' => $state['topics'], 'topicsReady' => true],
            default => $state,
        };
    }

    private static function select(array $state, array $ids): array
    {
        abort_if(array_diff($ids, array_column($state['topics'], 'id')) !== [], 422, 'Choose topics from this entry.');

        return [...$state, 'topicIds' => $ids, 'topicIndex' => 0, 'lesson' => null, 'turns' => []];
    }

    private static function next(array $state): array
    {
        $index = $state['topicIndex'] + 1;
        if ($index >= count($state['topicIds'])) {
            return [...$state, 'phase' => 'complete'];
        }

        return [...$state, 'topicIndex' => $index, 'lesson' => null, 'turns' => [], 'priorExercises' => []];
    }

    public static function question(array $state): array
    {
        $exercise = $state['lesson']['exercise'];
        $state['phase'] = 'exercise';
        $state['turns'][] = ['id' => 'question-'.count($state['turns']), 'role' => 'tutor', 'kind' => 'question',
            'text' => $exercise['instruction'], 'blocks' => $exercise['blocks'], 'segments' => []];

        return $state;
    }

    public static function stage(array $state, string $action): ?string
    {
        return match ($action) {
            'select' => 'lesson',
            'next' => $state['phase'] === 'complete' ? null : 'lesson',
            'answer' => self::answerStage($state),
            'message' => 'message',
            default => null,
        };
    }

    private static function answerStage(array $state): string
    {
        $turns = $state['turns'];
        if ((end($turns)['kind'] ?? null) === 'question') {
            return 'answer_check';
        }

        // A direct revision uses the same exercise. After a clarification the tutor needs the conversation.
        $previous = $turns[count($turns) - 2]['kind'] ?? null;

        return $state['phase'] === 'feedback' && $previous === 'answer' ? 'answer_check' : 'feedback';
    }
}
