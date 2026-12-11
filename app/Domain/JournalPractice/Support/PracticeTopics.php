<?php

namespace App\Domain\JournalPractice\Support;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PracticeTopics
{
    public static function validate(array $output, array $source): array
    {
        $data = Validator::make($output, [
            'topics' => ['present', 'array', 'list', 'max:6'],
            'topics.*.title' => ['required', 'string', 'max:150'],
            'topics.*.kind' => ['required', 'in:correction,optional'],
            'topics.*.reason' => ['required', 'string', 'max:1000'],
            'topics.*.target' => ['required', 'string', 'max:2000'],
            'topics.*.level' => ['required', 'string', 'max:300'],
            'topics.*.sourceIndexes' => ['required', 'array', 'list', 'min:1', 'max:30'],
            'topics.*.sourceIndexes.*' => ['required', 'integer', 'min:0', 'distinct'],
            'topics.*.starterObjective' => ['sometimes', 'string', Rule::in(StarterObjective::choices())],
        ])->validate();
        foreach ($data['topics'] as $index => &$topic) {
            self::ground($topic, $source['segments']);
            foreach (['title', 'reason', 'target'] as $field) {
                PracticeReadings::validate($topic[$field]);
            }
            $topic['id'] = 'point-'.($index + 1);
        }

        return $data['topics'];
    }

    private static function ground(array $topic, array $segments): void
    {
        $kinds = [];
        foreach ($topic['sourceIndexes'] as $index) {
            $kind = $segments[$index]['kind'] ?? 'plain';
            if ($kind === 'plain') {
                throw ValidationException::withMessages(['topics' => 'Each topic must refer to highlighted source feedback.']);
            }
            $kinds[] = $kind;
        }
        $expected = in_array('correction', $kinds, true) ? 'correction' : 'optional';
        if ($topic['kind'] !== $expected) {
            throw ValidationException::withMessages(['topics' => 'Optional improvements must not be presented as errors.']);
        }
    }
}
