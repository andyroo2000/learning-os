<?php

namespace App\Support\Audio;

use App\Support\Usage\ProviderUsage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class JevAudioPilot
{
    public function style(string $text): ?SpeechDeliveryStyle
    {
        $answer = $this->ask(['utterance' => $text], ['style'], .7)['style'] ?? [];
        if (! $this->above($answer['confidence'] ?? null, .75)) {
            return null;
        }

        return SpeechDeliveryStyle::tryFrom((string) ($answer['choice'] ?? ''));
    }

    public function flags(string $japanese, string $english): bool
    {
        $answers = $this->ask(compact('japanese', 'english'), ['cues', 'contrast'], 2.0);

        return $this->above(data_get($answers, 'cues.noul'), .85)
            || $this->above(data_get($answers, 'contrast.noul'), .90);
    }

    private function above(mixed $value, float $threshold): bool
    {
        return (is_float($value) || is_int($value)) && $value >= $threshold && $value <= 1;
    }

    private function ask(array $state, array $names, float $timeout): array
    {
        $key = config('journal.jev_key');
        if (blank($key)) {
            return [];
        }
        try {
            $model = config('journal.jev_model');
            static $questions;
            $questions ??= json_decode(file_get_contents(resource_path('jev-audio-questions.json')), true, flags: JSON_THROW_ON_ERROR);
            $response = ProviderUsage::request('typesafe', $model, [], fn () => Http::withToken($key)
                ->acceptJson()->withoutRedirecting()->connectTimeout(min(1.0, $timeout))->timeout($timeout)
                ->post(config('journal.jev_endpoint'), ['model' => $model, 'state' => $state,
                    'questions' => array_intersect_key($questions, array_flip($names))]));

            return $response->throw()->json('answers') ?? [];
        } catch (Throwable $exception) {
            Log::warning('Jev audio pilot unavailable', ['exception_type' => $exception::class]);

            return [];
        }
    }
}
