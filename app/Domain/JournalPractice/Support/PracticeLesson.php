<?php

namespace App\Domain\JournalPractice\Support;

use Illuminate\Support\Facades\Validator;

final class PracticeLesson
{
    public static function validate(array $output): array
    {
        $data = Validator::make($output, [
            'teaching.title' => ['required', 'string', 'max:150'],
            'teaching.explanation' => ['required', 'string', 'max:4000'],
            ...PracticeReadings::blockRules('teaching.examples'),
            'teaching.examples' => ['required', 'array', 'list', 'min:1', 'max:6'],
            'exercise.format' => ['required', 'in:dialogue,situation,combine,transform,blank'],
            'exercise.instruction' => ['required', 'string', 'max:2000'],
            ...PracticeReadings::blockRules('exercise.blocks'),
            'exercise.rubric.objective' => ['required', 'string', 'max:2000'],
            'exercise.rubric.modelAnswer' => ['required', 'string', 'max:2000'],
            'exercise.rubric.reinforcement' => ['sometimes', 'required', 'string', 'regex:/'.PracticeSchema::REINFORCEMENT_PATTERN.'/uD'],
            'exercise.rubric.alternatives' => ['present', 'array', 'list', 'max:10'],
            'exercise.rubric.alternatives.*' => ['required', 'string', 'max:2000'],
            'exercise.rubric.criteria' => ['required', 'array', 'list', 'min:1', 'max:10'],
            'exercise.rubric.criteria.*' => ['required', 'string', 'max:2000'],
        ])->validate();
        PracticeReadings::validate($data['teaching']['title']);
        PracticeReadings::validate($data['teaching']['explanation']);
        PracticeReadings::validate($data['exercise']['instruction']);
        PracticeReadings::blocks($data['teaching']['examples']);
        PracticeReadings::blocks($data['exercise']['blocks']);

        return $data;
    }
}
