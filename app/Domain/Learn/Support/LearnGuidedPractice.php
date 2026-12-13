<?php

namespace App\Domain\Learn\Support;

final class LearnGuidedPractice
{
    public static function optIn(array $state, array $lesson, array $input): array
    {
        if ($input['action'] !== 'message' || empty($input['guided'])) {
            return $state;
        }
        // Keep standalone workbooks, review runs and lessons without practice on their usual path.
        if (LearnPracticeSequence::active($state, $lesson)) {
            $state['guided'] = true;
        }

        return $state;
    }

    public static function offer(array $state, int $turn): array
    {
        $offer = $state['phase'] === 'check' ? 'start' : 'more';
        $state['practiceOffer'] = $offer;
        $state['turns'][$turn]['practiceOffer'] = $offer;

        return $state;
    }

    public static function choose(array $state, array $lesson, array $input, ?array $prompt): array
    {
        abort_unless(isset($state['practiceOffer']), 422, 'There is no open practice choice.');
        $practice = $input['action'] === 'practice';
        $next = $practice
            ? LearnPracticeSequence::practice(LearnNavigation::remember($state), $lesson)
            : LearnProgress::advance($state, $lesson);
        abort_unless($next, 422, 'There are no more exercises for this point.');
        $next['turns'][] = [
            'id' => $input['requestId'], 'stepKey' => LearnProgress::stepKey($state),
            'text' => $input['text'] ?? ($practice ? 'Yes, please' : 'No, thanks'),
            'kind' => 'acknowledge', 'message' => 'Let’s continue.', 'segments' => [],
            'prompt' => $prompt, 'nextStepKey' => LearnProgress::stepKey($next),
        ];

        return $next;
    }
}
