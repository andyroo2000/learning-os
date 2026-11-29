<?php

namespace App\Domain\JournalPractice\Services;

use App\Domain\JournalPractice\Support\PracticeSchema;
use App\Support\Usage\ProviderUsage;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class PracticeProvider
{
    public function generate(string $stage, array $context): array
    {
        $key = trim((string) config('services.openai.api_key'));
        if ($key === '') {
            throw new RuntimeException('Practice generation is not configured.');
        }
        if ($stage === 'lesson' && $context['input']['action'] === 'another') {
            $stage = 'exercise';
        }
        $response = ProviderUsage::request('openai', (string) config('journal.model'), [], fn () => Http::baseUrl((string) config('services.openai.base_url'))
            ->withToken($key)->acceptJson()->asJson()->connectTimeout(5)->timeout(75)
            ->post('/responses', $this->payload($stage, $context)));

        $output = $this->decode($response);

        return $stage === 'exercise' ? ['exercise' => $output['exercise'], 'teaching' => $context['teaching']] : $output;
    }

    private function decode(Response $response): array
    {
        if (! $response->successful() || $response->json('status') !== 'completed') {
            throw new RuntimeException('Practice generation did not complete.');
        }
        $content = collect($response->json('output', []))->where('type', 'message')->pluck('content')->flatten(1);
        if ($content->contains('type', 'refusal')) {
            throw new RuntimeException('Practice generation could not answer this request.');
        }
        $decoded = json_decode($content->where('type', 'output_text')->pluck('text')->implode(''), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new RuntimeException('Practice generation returned invalid data.');
        }

        return $decoded;
    }

    private function instructions(string $stage): string
    {
        $parts = ['common', $stage];
        if ($stage === 'lesson') {
            $parts[] = 'exercise';
        }

        return implode("\n\n", array_map(fn ($part) => File::get(resource_path('prompts/journal-practice/'.$part.'.txt')), $parts));
    }

    private function payload(string $stage, array $context): array
    {
        return ['model' => config('journal.model'), 'reasoning' => ['effort' => config('journal.reasoning_effort')],
            'store' => false, 'max_output_tokens' => 10000, 'prompt_cache_key' => 'journal-practice-'.$stage.'-v1',
            'input' => [
                ['role' => 'system', 'content' => $this->instructions($stage)],
                ['role' => 'user', 'content' => json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
            ],
            'text' => ['format' => ['type' => 'json_schema', 'name' => 'journal_practice_'.$stage, 'strict' => true, 'schema' => PracticeSchema::forStage($stage)]],
        ];
    }
}
