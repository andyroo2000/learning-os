<?php

namespace App\Domain\JournalPractice\Support;

use App\Domain\Journal\Actions\GetJournalTutor;
use App\Domain\JournalPractice\Models\PracticeOperation;

final class PracticeContext
{
    public static function forOperation(PracticeOperation $operation): array
    {
        $session = $operation->session;
        $state = $session->state;
        if (isset($operation->input['starterTopic'])) {
            $state['topicIds'] = [$operation->input['starterTopic']];
            $state['topicIndex'] = 0;
        }
        $context = ['source' => $session->source, 'topic' => PracticeState::topic($state),
            'teaching' => $state['lesson']['teaching'] ?? null, 'exercise' => $state['lesson']['exercise'] ?? null,
            'conversation' => array_slice($state['turns'], -12), 'input' => $operation->input,
            'priorExercises' => $state['priorExercises'],
            'tutor' => app(GetJournalTutor::class)->handle($session->user_id)];
        if ($operation->input['action'] === 'another') {
            $context['priorExercises'][] = $state['lesson']['exercise'];
        }
        if ($operation->draft !== null) {
            $context += ['draft' => $operation->draft['lesson'] ?? null, 'reviewIssues' => $operation->draft['issues'] ?? null];
        }
        if ($operation->stage === 'review' && ($operation->draft['fromCatalog'] ?? false)) {
            $context['catalogReview'] = true;
        }

        return $context;
    }
}
