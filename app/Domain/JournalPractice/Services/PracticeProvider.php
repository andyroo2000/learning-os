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
            return PracticeRequest::send($this->payload($stage, $context, fast: true), 12);
        }
        $output = $this->tutor($stage, $context);

        return $stage === 'exercise' ? ['exercise' => $output['exercise'], 'teaching' => $context['teaching']] : $output;
    }

    public static function usesFastModel(string $stage): bool
    {
        return filled(config('journal.practice_fast_model')) && match ($stage) {
            'topics' => true,
            'feedback' => config('journal.practice_fast_feedback'),
            default => false,
        };
    }

    public function tutor(string $stage, array $context): array
    {
        // Leave time in the 85-second job for a failed fast attempt and state publication.
        $timeout = self::usesFastModel($stage) ? 60 : 75;

        return PracticeRequest::send($this->payload($stage, $context), $timeout);
    }

    private function instructions(string $stage, bool $fast, array $context): string
    {
        $parts = ['common', $stage];
        if ($stage === 'topics' && config('journal.practice_starter_catalog')) {
            $parts[] = 'starter-objectives';
        }
        if ($context['catalogReview'] ?? false) {
            $parts[] = 'catalog-review';
        }
        if ($fast) {
            $parts[] = 'fast-'.$stage;
        }
        if ($stage === 'lesson') {
            $parts[] = 'exercise';
        }

        return implode("\n\n", array_map(fn ($part) => File::get(resource_path('prompts/journal-practice/'.$part.'.txt')), $parts));
    }

    private function schema(string $stage, bool $fast): array
    {
        $schema = PracticeSchema::forStage($stage);
        if ($fast && $stage === 'topics') {
            // Short topic labels can name Japanese forms in kana. The source feedback
            // and full teaching still use annotated kanji.
            foreach (['title', 'reason', 'target'] as $field) {
                $schema['properties']['topics']['items']['properties'][$field]['pattern'] = '^[ -~ぁ-ゖァ-ヺー、。・〜～「」『』（）：！？“”‘’–—…]+$';
            }
        }

        return $schema;
    }

    private function payload(string $stage, array $context, bool $fast = false): array
    {
        return ['model' => $fast ? config('journal.practice_fast_model') : config('journal.model'),
            'reasoning' => ['effort' => $fast ? 'low' : config('journal.reasoning_effort')],
            'store' => false, 'max_output_tokens' => 10000, 'prompt_cache_key' => 'journal-practice-'.$stage.'-v1',
            'input' => [
                ['role' => 'system', 'content' => $this->instructions($stage, $fast, $context)],
                ['role' => 'user', 'content' => json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
            ],
            'text' => ['format' => ['type' => 'json_schema', 'name' => 'journal_practice_'.$stage, 'strict' => true, 'schema' => $this->schema($stage, $fast)]],
        ];
    }
}
