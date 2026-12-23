<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Media\Models\MediaAsset;
use App\Domain\Study\Exceptions\StudyPreviewMediaGenerationException;
use App\Domain\Study\Services\StudyGeneratedSpeechMedia;
use App\Domain\Study\Support\StudyCardGenerationDefaults;
use App\Domain\Study\Support\StudyMediaGenerationRateLimiter;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\RateLimiter;

final class ProcessClozeVoiceVariant
{
    // Leave room in the shared ten-per-minute allowance for interactive generation.
    private const BACKGROUND_LIMIT = 8;

    public function __construct(
        private readonly ClozePilotAccess $access,
        private readonly StudyGeneratedSpeechMedia $speech,
        private readonly StudyMediaGenerationRateLimiter $limiter,
    ) {}

    public function handle(string $variantId): void
    {
        $input = $this->pending($variantId);
        if ($input === null) {
            return;
        }
        $key = $this->limiter->keyFor($input['owner']);
        if (RateLimiter::tooManyAttempts($key, self::BACKGROUND_LIMIT)) {
            throw StudyPreviewMediaGenerationException::spendLimitExceeded(RateLimiter::availableIn($key));
        }

        // Never hold the learner's review lock across a speech provider or storage request.
        $asset = $this->speech->generate($input['owner'], $input['text'], $input['voice'])->mediaAsset;
        $attached = false;
        try {
            $attached = $this->access->locked($input['owner'], $input['target'],
                fn (): bool => $this->attach($variantId, $input, $asset));
        } catch (ModelNotFoundException) {
            // The target was deleted while generation was in progress.
        } finally {
            if (! $attached) {
                $this->speech->discardIfUnreferenced($asset);
            }
        }
    }

    /** @return array{owner:int,target:string,card:string,context:string,base:string,voice:string,text:string}|null */
    private function pending(string $id): ?array
    {
        $variant = ClozeVoiceVariant::query()->whereNull('media_asset_id')->find($id);
        if (! $variant || ! in_array($variant->voice_id, StudyCardGenerationDefaults::VOICE_IDS, true)) {
            return null;
        }
        $context = ClozePilotContext::query()->whereNull('removed_at')->whereNull('disabled_at')
            ->where('revision', '>', 0)->find($variant->context_id);
        if (! $context || ClozeVoiceVariant::baseAudioId($context) !== $variant->base_audio_id) {
            return null;
        }
        $content = $context->published_content;
        $text = trim($content['pronunciation'] ?? '') ?: trim($content['sentence'] ?? '');
        if ($text === '' || $variant->voice_id === ($content['voice_id'] ?? null)) {
            return null;
        }

        $target = $this->ownerOfRecording($context, $variant->base_audio_id);
        if (! $target) {
            return null;
        }

        return [
            'owner' => $target->user_id, 'target' => $target->id, 'card' => $target->production_card_id,
            'context' => $context->id, 'base' => $variant->base_audio_id, 'voice' => $variant->voice_id, 'text' => $text,
        ];
    }

    private function ownerOfRecording(ClozePilotContext $context, string $baseId): ?ClozePilotTarget
    {
        $target = ClozePilotTarget::query()->find($context->target_id);
        if (! $target) {
            return null;
        }
        $card = Card::query()->ownedByActiveDeck($target->user_id)
            ->where('cards.cloze_pilot_target_id', $target->id)->find($target->production_card_id);
        if (! $card || ! $card->mediaAssets()->where('media_assets.user_id', $target->user_id)->whereKey($baseId)->exists()) {
            return null;
        }

        return $target;
    }

    private function attach(string $id, array $input, MediaAsset $asset): bool
    {
        // Recheck the published sentence and recording under the owner lock. Concurrent
        // draft and translation changes are harmless when the spoken text is identical.
        if ($this->pending($id) !== $input) {
            return false;
        }
        $updated = ClozeVoiceVariant::query()->whereKey($id)->whereNull('media_asset_id')
            ->update(['media_asset_id' => $asset->id]);
        if ($updated !== 1) {
            return false;
        }
        Card::query()->findOrFail($input['card'])->mediaAssets()->syncWithoutDetaching([$asset->id]);

        return true;
    }
}
