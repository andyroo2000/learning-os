<?php

namespace App\Domain\Learn\Support;

final class LearnPracticeSequence
{
    public static function active(array $state, array $lesson): bool
    {
        return ! empty($lesson['practiceAfter']) && ! ($state['reviewing'] ?? false)
            && ($state['phase'] === 'check' || isset($state['practiceAfterIndex']));
    }

    public static function progress(array $state, array $lesson): array
    {
        if ($state['phase'] === 'complete' && ! empty($lesson['practiceAfter'])) {
            return ['stepIndex' => count($lesson['checks']) + count($lesson['exercises']) - 1];
        }
        if (! self::active($state, $lesson)) {
            return [];
        }

        if (! empty($state['guided'])) {
            return ['stepIndex' => self::guidedIndex($state, $lesson)];
        }

        // Count only work in the explanations reached so far, even after a workbook detour.
        $checks = $state['index'];
        $answered = self::answered($state);
        if (isset($state['practiceAfterIndex'])) {
            $checks = $state['practiceAfterIndex'] + 1;
            // Sending or revising an answer must not move the progress bar.
            unset($answered['exercise:'.$state['index']]);
        }
        $earlier = array_slice(self::groups($lesson), 0, $checks);
        $done = array_intersect_key($answered, array_merge(...$earlier));

        return ['stepIndex' => $checks + count($done)];
    }

    private static function guidedIndex(array $state, array $lesson): int
    {
        // Optional exercises that were skipped still occupy their original slots in the progress bar.
        $check = $state['practiceAfterIndex'] ?? $state['index'];
        $groups = self::groups($lesson);
        $start = $check + count(array_merge(...array_slice($groups, 0, $check)));
        if ($state['phase'] === 'check') {
            return $start;
        }

        $position = array_search($state['index'], array_values($groups[$check]), true);

        return $position === false ? $start : $start + $position + 1;
    }

    public static function advance(array $state, array $lesson): array
    {
        if (empty($state['guided'])) {
            $practice = self::practice($state, $lesson, catchUp: true);
            if ($practice) {
                return $practice;
            }
        }
        $check = $state['practiceAfterIndex'] ?? $state['index'];
        $last = $check === array_key_last($lesson['checks']);
        unset($state['practiceAfterIndex'], $state['practiceOffer']);
        if ($last) {
            unset($state['guided']);
        }

        return [...$state, 'phase' => $last ? 'complete' : 'check',
            'index' => $last ? 0 : $check + 1, 'answered' => false];
    }

    public static function practice(array $state, array $lesson, bool $catchUp = false): ?array
    {
        $groups = self::groups($lesson);
        $check = $state['practiceAfterIndex'] ?? $state['index'];
        $last = $check === array_key_last($groups);
        $questions = $groups[$check];
        if ($catchUp && $last) {
            // A learner already part-way through an older lesson may have missed earlier practice.
            $questions += array_merge(...$groups);
        }
        $remaining = array_diff_key($questions, self::answered($state));
        if (! $remaining) {
            return null;
        }

        unset($state['practiceOffer']);

        return [...$state, 'practiceAfterIndex' => $check, 'phase' => 'exercise',
            'index' => reset($remaining), 'answered' => false];
    }

    /** Group stable workbook indices by explanation without renumbering existing turns and drafts. */
    private static function groups(array $lesson): array
    {
        $indices = array_flip(array_column($lesson['exercises'], 'id'));
        $groups = [];
        foreach ($lesson['checks'] as $index => $check) {
            $groups[$index] = [];
            foreach ($lesson['practiceAfter'][$check['id']] ?? [] as $id) {
                $question = $indices[$id];
                $groups[$index]['exercise:'.$question] = $question;
            }
        }

        return $groups;
    }

    private static function answered(array $state): array
    {
        $questions = [];
        foreach ($state['turns'] as $turn) {
            if ($turn['kind'] === 'answer' && str_starts_with($turn['stepKey'], 'exercise:')) {
                $questions[$turn['stepKey']] = true;
            }
        }

        return $questions;
    }
}
