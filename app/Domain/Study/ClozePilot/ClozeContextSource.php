<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Media\Models\MediaAsset;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ClozeContextSource
{
    public static function copy(int $userId, string $cardId, int $expectedRevision): array
    {
        $card = Card::query()->ownedByActiveDeck($userId)->where('cards.id', strtolower($cardId))->firstOrFail();
        if ($card->content_revision !== $expectedRevision) {
            throw new ClozePilotConflict('source_changed', 'The source card changed. Preview it again.');
        }
        $answer = $card->answer_json ?? [];
        $sentence = $answer['restoredText'] ?? $answer['expression'] ?? '';
        if ($sentence === '') {
            throw ValidationException::withMessages(['source_card_id' => 'Choose a card with a complete sentence.']);
        }
        // Restore every source blank. The editor selects exactly one occurrence afterwards.
        $sentence = preg_replace('/\{\{c\d+::([^{}:]+)(?:::[^{}]*)?\}\}/u', '$1', $sentence);
        $audio = $answer['answerAudio'] ?? $card->prompt_json['cueAudio'] ?? null;
        if ($audio !== null) {
            Validator::make(['audio' => $audio], ['audio' => ['array'], 'audio.id' => ['required', 'string', 'ulid']])->validate();
            MediaAsset::query()->where('user_id', $userId)->findOrFail(strtolower($audio['id']));
        }

        return [
            'sentence' => $sentence,
            'reading' => $answer['restoredTextReading'] ?? $answer['expressionReading'] ?? null,
            'translation' => $answer['meaning'] ?? $answer['sentenceEn'] ?? null,
            'audio_asset_id' => $audio['id'] ?? null, 'audio_text' => $audio === null ? null : $sentence,
            'audio_source' => self::audioSource($audio),
            'voice_id' => $answer['answerAudioVoiceId'] ?? null,
            'source_reference' => $card->book_reference,
            'source_card_id' => $card->id, 'source_revision' => $card->content_revision,
        ];
    }

    private static function audioSource(?array $audio): ?string
    {
        $source = $audio['source'] ?? null;

        return in_array($source, ['imported', 'generated', 'recorded'], true) ? $source : null;
    }
}
