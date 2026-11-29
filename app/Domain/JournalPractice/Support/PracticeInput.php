<?php

namespace App\Domain\JournalPractice\Support;

use Illuminate\Support\Facades\Validator;

final class PracticeInput
{
    public static function rules(): array
    {
        return ['requestId' => ['required', 'uuid'], 'expectedVersion' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'action' => ['required', 'in:select,ready,answer,message,another,next,finish,restart'],
            'text' => ['required_if:action,answer,message', 'nullable', 'string', 'max:3000', 'not_regex:/\x00/'],
            'topicIds' => ['required_if:action,select', 'array', 'list', 'min:1', 'max:6'],
            'topicIds.*' => ['required', 'string', 'regex:/^point-[1-6]$/', 'distinct']];
    }

    public static function validate(array $input): array
    {
        $data = Validator::make($input, self::rules())->validate();
        $data['requestId'] = strtolower($data['requestId']);
        $data['expectedVersion'] = (int) $data['expectedVersion'];

        return $data;
    }
}
