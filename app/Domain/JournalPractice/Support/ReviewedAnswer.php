<?php

namespace App\Domain\JournalPractice\Support;

final class ReviewedAnswer
{
    public static function matches(array $exercise, string $answer): bool
    {
        $rubric = $exercise['rubric'];
        $candidate = self::normalize($answer);
        foreach ([$rubric['modelAnswer'], ...$rubric['alternatives']] as $reviewed) {
            // An annotated spelling matches its surface form, never an arbitrary homophone.
            $surface = preg_replace('/([\p{Han}々〆]+)\[[ぁ-ゖァ-ヺー]+\]/u', '$1', $reviewed);
            if ($candidate !== '' && $candidate === self::normalize($surface)) {
                return true;
            }
        }

        return false;
    }

    private static function normalize(string $text): string
    {
        return preg_replace('/^\s+|。?\s*$/u', '', $text);
    }

    public static function onMatch(array $state, array $input): ?array
    {
        $exercise = $state['lesson']['exercise'];
        if (! self::matches($exercise, $input['text'])) {
            return null;
        }

        // A grader can accept other phrasing for which this explanation may be untrue.
        $state = self::acknowledge($state, $input);
        if (isset($exercise['rubric']['reinforcement'])) {
            $state['turns'][array_key_last($state['turns'])]['reinforcement'] = $exercise['rubric']['reinforcement'];
        }

        return $state;
    }

    public static function acknowledge(array $state, array $input): array
    {
        $state = PracticeResult::feedback($state, $input, ['kind' => 'answer', 'segments' => [],
            'message' => 'いいですね！', 'examples' => []]);
        $state['turns'][array_key_last($state['turns'])]['kind'] = 'correct';

        return $state;
    }
}
