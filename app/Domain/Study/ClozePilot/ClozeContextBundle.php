<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Media\Models\MediaAsset;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class ClozeContextBundle
{
    public static function make(int $userId, array $content): array
    {
        $audio = MediaAsset::query()->where('user_id', $userId)->findOrFail(strtolower($content['audio_asset_id']));
        if (! str_starts_with((string) $audio->mime_type, 'audio/') || ! Storage::disk($audio->disk)->exists($audio->path)) {
            throw ValidationException::withMessages(['audio_asset_id' => 'Choose ready, matching full-sentence audio.']);
        }

        return [
            'prompt' => ['clozeText' => ClozeContextContent::cloze($content), 'clozeHint' => $content['cue'] ?? null],
            'answer' => [
                'expression' => $content['sentence'], 'expressionReading' => $content['reading'],
                'restoredText' => $content['sentence'], 'restoredTextReading' => $content['reading'],
                'meaning' => $content['translation'], 'sentenceEn' => $content['translation'],
                'acceptedAnswers' => $content['accepted_answers'] ?? [],
                'answerAudio' => self::audioReference($audio, $content['audio_source'] ?? null),
            ],
        ];
    }

    public static function audioReference(MediaAsset $audio, ?string $source = null): array
    {
        return [
            'id' => $audio->id, 'filename' => $audio->original_filename ?? basename($audio->path),
            'url' => '/api/media-assets/'.$audio->id.'/content', 'mediaKind' => 'audio',
            'source' => $source ?? (str_starts_with($audio->path, 'study/generated/') ? 'generated' : 'imported'),
        ];
    }
}
