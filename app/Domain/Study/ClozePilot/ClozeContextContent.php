<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Study\Support\StudyRubyText;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ClozeContextContent
{
    public static function published(ClozePilotContext $context): ?array
    {
        if ($context->published_content !== null || $context->revision === 0) {
            return $context->published_content;
        }
        $prompt = $context->bundle['prompt'];
        $answer = $context->bundle['answer'];
        if (preg_match('/\{\{c\d+::([^{}:]+)(?:::[^{}]*)?\}\}/u', $prompt['clozeText'], $matches, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        return [
            'sentence' => $answer['restoredText'],
            'blank_start' => mb_strlen(substr($prompt['clozeText'], 0, $matches[0][1])),
            'blank_length' => mb_strlen($matches[1][0]),
            'reading' => $answer['restoredTextReading'],
            'translation' => $answer['sentenceEn'], 'cue' => $prompt['clozeHint'] ?? null,
            'audio_asset_id' => $answer['answerAudio']['id'], 'audio_text' => $answer['restoredText'],
            'voice_id' => $answer['answerAudioVoiceId'] ?? null,
        ];
    }

    public static function draft(array $input): array
    {
        return Validator::make($input, [
            'sentence' => ['present', 'string', 'max:500'],
            'blank_start' => ['nullable', 'integer', 'min:0', 'max:499'],
            'blank_length' => ['nullable', 'integer', 'min:1', 'max:500'],
            'reading' => ['nullable', 'string', 'max:1000'],
            'translation' => ['nullable', 'string', 'max:1000'],
            'cue' => ['nullable', 'string', 'max:120'],
            'accepted_answers' => ['sometimes', 'array', 'max:10'],
            'accepted_answers.*' => ['required', 'string', 'max:200'],
            'audio_asset_id' => ['nullable', 'string', 'ulid'],
            'audio_text' => ['nullable', 'string', 'max:500'],
            'audio_source' => ['nullable', 'string', 'in:imported,generated,recorded'],
            'pronunciation' => ['nullable', 'string', 'max:1000'],
            'voice_id' => ['nullable', 'string', 'max:100'],
            'source_reference' => ['nullable', 'string', 'max:2000'],
        ])->validate();
    }

    public static function publish(array $draft): array
    {
        $data = self::draft($draft);
        Validator::make($data, [
            'sentence' => ['required'], 'blank_start' => ['required'], 'blank_length' => ['required'],
            'reading' => ['required'], 'translation' => ['required'],
            'audio_asset_id' => ['required'], 'audio_text' => ['required'],
        ])->validate();
        self::assertSentence($data);
        self::assertBlank($data);
        $sentence = $data['sentence'];
        $plainReading = StudyRubyText::withoutWhitespace(StudyRubyText::rubyPlainText($data['reading']));
        if ($plainReading !== StudyRubyText::withoutWhitespace($sentence) || $data['audio_text'] !== $sentence) {
            throw ValidationException::withMessages(['reading' => 'The full reading and verified audio must match this sentence.']);
        }

        return $data;
    }

    private static function assertSentence(array $data): void
    {
        $sentence = $data['sentence'];
        if (strip_tags($sentence) !== $sentence || str_contains($sentence, '{{')) {
            throw ValidationException::withMessages(['sentence' => 'Use a complete plain-text sentence, without cloze markup.']);
        }
        if ((int) $data['blank_start'] + (int) $data['blank_length'] > mb_strlen($sentence)) {
            throw ValidationException::withMessages(['blank_length' => 'Select an expression inside the sentence.']);
        }
    }

    public static function cloze(array $content): string
    {
        $start = (int) $content['blank_start'];
        $length = (int) $content['blank_length'];

        return mb_substr($content['sentence'], 0, $start).'{{c1::'
            .mb_substr($content['sentence'], $start, $length).'}}'
            .mb_substr($content['sentence'], $start + $length);
    }

    private static function assertBlank(array $content): void
    {
        $answer = mb_substr($content['sentence'], (int) $content['blank_start'], (int) $content['blank_length']);
        if (trim($answer) === '' || preg_match('/[{}:]/u', $answer) === 1) {
            throw ValidationException::withMessages(['blank_length' => 'Select a Japanese expression without cloze delimiters.']);
        }
    }

    public static function speechSignature(array $content): string
    {
        return hash('sha256', json_encode([
            $content['sentence'], $content['pronunciation'] ?? null, $content['voice_id'] ?? null,
        ], JSON_THROW_ON_ERROR));
    }
}
