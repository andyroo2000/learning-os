<?php

namespace App\Domain\Learn\Actions;

use App\Domain\Journal\Actions\GetJournalTutor;
use App\Domain\Learn\Models\LearnSession;
use App\Domain\Learn\Services\GenerateLearnFeedback;
use App\Domain\Learn\Support\LearnCatalog;
use App\Domain\Learn\Support\LearnGuidedPractice;
use App\Domain\Learn\Support\LearnNavigation;
use App\Domain\Learn\Support\LearnPracticeSequence;
use App\Domain\Learn\Support\LearnProgress;
use Illuminate\Support\Arr;
use Throwable;

final class RespondToLearnSession
{
    public function __construct(private LearnSessionWrites $writes, private GenerateLearnFeedback $tutor, private LearnCatalog $catalog) {}

    public function handle(LearnSession $session, array $input): LearnSession
    {
        if ($session->last_request_id === $input['requestId']) {
            return $session;
        }
        $this->writes->claim($session, $input);
        try {
            $tutor = app(GetJournalTutor::class)->handle($session->user_id);
            $state = $this->transition($session, $input, $tutor);

            return $this->writes->complete($session, $input, $state);
        } finally {
            $this->writes->release($session, $input['requestId']);
        }
    }

    private function transition(LearnSession $session, array $input, string $tutor): array
    {
        $lesson = $this->catalog->find($session->lesson_id);
        $state = $session->state;
        $stages = ['understand' => 'check', 'ready' => 'ready', 'workbook' => 'exercise', 'reflect' => 'complete'];
        if (isset($stages[$input['action']])) {
            return LearnNavigation::go($state, $stages[$input['action']], $lesson);
        }
        if ($input['action'] === 'previous') {
            return LearnProgress::previous($state);
        }
        if ($input['action'] === 'next') {
            return LearnProgress::advance($state, $lesson);
        }
        if ($input['action'] === 'review') {
            return LearnProgress::review($state);
        }
        if ($input['action'] === 'restart') {
            return LearnProgress::initial();
        }

        return $this->reply($lesson, $state, $input, $tutor);
    }

    private function reply(array $lesson, array $state, array $input, string $tutor): array
    {
        $state = LearnGuidedPractice::optIn($state, $lesson, $input);
        $prompt = $this->catalog->prompt($lesson, $state);
        abort_if($input['action'] === 'answer' && ! $prompt, 422, 'There is no question to answer yet.');
        abort_if(count($state['turns']) >= 160, 422, 'This session is full. Restart the lesson to continue.');
        if (in_array($input['action'], ['practice', 'skipPractice'], true)) {
            return LearnGuidedPractice::choose($state, $lesson, $input, $prompt);
        }
        if (isset($state['practiceOffer'])) {
            // Only a choice resolves an offer. A follow-up question can never re-grade the answer.
            $input['action'] = 'clarify';
        }
        try {
            $feedback = $this->tutor->handle($lesson, $state, $input, $tutor);
        } catch (Throwable $error) {
            report($error);
            abort(503, 'The tutor could not respond. Your answer has not been submitted; please try again.');
        }

        // Keep the provider verdict out of the transcript and the next prompt's context.
        $accepted = Arr::pull($feedback, 'accepted', false);
        $replied = LearnProgress::reply($state, $input, [...$feedback, 'prompt' => $prompt]);

        // Legacy clients send a separate next action after an explicit answer.
        return $input['action'] === 'message' ? $this->afterMessage($replied, $lesson, $accepted) : $replied;
    }

    private function afterMessage(array $state, array $lesson, bool $accepted): array
    {
        $index = array_key_last($state['turns']);
        $kind = $state['turns'][$index]['kind'];
        $exerciseAnswer = $kind === 'answer' && $state['phase'] === 'exercise';
        if ($exerciseAnswer && $accepted) {
            $state['turns'][$index]['correct'] = true;
        } elseif ($kind !== 'acknowledge') {
            return $state;
        }
        if (! empty($state['guided']) && LearnPracticeSequence::practice($state, $lesson)) {
            return LearnGuidedPractice::offer($state, $index);
        }

        // Keep the original destination even if the learner later navigates elsewhere.
        $next = LearnProgress::advance($state, $lesson);
        if ($exerciseAnswer) {
            $next['turns'][$index]['nextStepKey'] = LearnProgress::stepKey($next);
        }

        return $next;
    }
}
