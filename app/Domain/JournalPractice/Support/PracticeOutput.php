<?php

namespace App\Domain\JournalPractice\Support;

use App\Domain\JournalPractice\Models\PracticeOperation;
use Illuminate\Support\Facades\Validator;

final class PracticeOutput
{
    public static function validate(PracticeOperation $operation, array $output): array
    {
        return match ($operation->stage) {
            'topics' => PracticeTopics::validate($output, $operation->session->source),
            'lesson' => PracticeLesson::validate($output),
            'review' => Validator::make($output, ['approved' => ['required', 'boolean'], 'issues' => ['present', 'string', 'max:6000']])->validate(),
            'feedback', 'message' => PracticeFeedback::validate($output, $operation->input['text'], $operation->stage === 'feedback'),
        };
    }
}
