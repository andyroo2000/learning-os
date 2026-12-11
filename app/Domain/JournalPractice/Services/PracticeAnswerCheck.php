<?php

namespace App\Domain\JournalPractice\Services;

use Illuminate\Support\Facades\File;
use Throwable;

class PracticeAnswerCheck
{
    public function accepts(array $exercise, string $answer): bool
    {
        unset($exercise['rubric']['reinforcement']);
        if (app(JevAnswerCheck::class)->accepts($exercise, $answer)) {
            return true;
        }
        $model = trim((string) config('journal.practice_check_model'));
        if ($model === '' || blank(config('services.openai.api_key'))) {
            return false;
        }
        try {
            $result = PracticeRequest::send($this->payload($model, $exercise, $answer), 2);
        } catch (Throwable $error) {
            report($error);

            return false;
        }

        return $result === ['verdict' => 'accept'];
    }

    private function payload(string $model, array $exercise, string $answer): array
    {
        return ['model' => $model, 'reasoning' => ['effort' => 'low'], 'store' => false, 'max_output_tokens' => 256,
            'input' => [
                ['role' => 'system', 'content' => File::get(resource_path('prompts/journal-practice/answer-check.txt'))],
                ['role' => 'user', 'content' => json_encode(['exercise' => $exercise, 'learnerAnswer' => $answer], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
            ],
            'text' => ['format' => ['type' => 'json_schema', 'name' => 'practice_check', 'strict' => true,
                'schema' => ['type' => 'object', 'properties' => ['verdict' => ['type' => 'string', 'enum' => ['accept', 'tutor']]],
                    'required' => ['verdict'], 'additionalProperties' => false]]]];
    }
}
