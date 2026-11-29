<?php

namespace App\Domain\JournalPractice\Services;

use App\Support\Usage\ProviderUsage;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class PracticeRequest
{
    public static function send(array $payload, int $timeout): array
    {
        $key = trim((string) config('services.openai.api_key'));
        if ($key === '') {
            throw new RuntimeException('Practice generation is not configured.');
        }
        $response = ProviderUsage::request('openai', $payload['model'], [], fn () => Http::baseUrl((string) config('services.openai.base_url'))
            ->withToken($key)->acceptJson()->asJson()->connectTimeout(min(5, $timeout))->timeout($timeout)
            ->post('/responses', $payload));

        return self::decode($response);
    }

    private static function decode(Response $response): array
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
}
