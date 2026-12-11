<?php

namespace App\Domain\JournalPractice\Services;

use App\Domain\JournalPractice\Support\PracticeSchema;
use Illuminate\Support\Facades\File;

class PracticeProvider
{
    public function generate(string $stage, array $context): array
    {
        if ($stage === 'lesson' && $context['input']['action'] === 'another') {
            $stage = 'exercise';
        }
        if (self::usesFastModel($stage)) {
            return PracticeRequest::send($this->payload($stage, $context, config('journal.practice_fast_model'), 'low'), 12);
        }
        $output = $this->tutor($stage, $context);

        return $stage === 'exercise' ? ['exercise' => $output['exercise'], 'teaching' => $context['teaching']] : $output;
    }

    public static function usesFastModel(string $stage): bool
    {
        return in_array($stage, ['topics', 'feedback'], true) && filled(config('journal.practice_fast_model'));
    }

    public function tutor(string $stage, array $context): array
    {
        // Leave time in the 85-second job for a failed fast attempt and state publication.
        $timeout = self::usesFastModel($stage) ? 60 : 75;

        return PracticeRequest::send($this->payload($stage, $context, config('journal.model'), config('journal.reasoning_effort')), $timeout);
    }

    private function instructions(string $stage): string
    {
        $parts = ['common', $stage];
        if ($stage === 'lesson') {
            $parts[] = 'exercise';
        }

        return implode("\n\n", array_map(fn ($part) => File::get(resource_path('prompts/journal-practice/'.$part.'.txt')), $parts));
    }

    private function payload(string $stage, array $context, string $model, string $effort): array
    {
        return ['model' => $model, 'reasoning' => ['effort' => $effort],
            'store' => false, 'max_output_tokens' => 10000, 'prompt_cache_key' => 'journal-practice-'.$stage.'-v1',
            'input' => [
                ['role' => 'system', 'content' => $this->instructions($stage)],
                ['role' => 'user', 'content' => json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
            ],
            'text' => ['format' => ['type' => 'json_schema', 'name' => 'journal_practice_'.$stage, 'strict' => true, 'schema' => PracticeSchema::forStage($stage)]],
        ];
    }
}
