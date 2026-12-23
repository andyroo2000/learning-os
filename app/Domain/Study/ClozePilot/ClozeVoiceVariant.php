<?php

namespace App\Domain\Study\ClozePilot;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class ClozeVoiceVariant extends Model
{
    use HasUlids;

    // Keep the actual speaker on the stored recording, but present the learner's
    // original random choice to editors that use a null voice for this option.
    public static function editable(ClozePilotContext $context, ?bool $hasVariants = null): ?array
    {
        $content = $context->draft ?? ClozeContextContent::published($context);
        if ($content !== null && self::rotates($context, $content, $hasVariants)) {
            $content['voice_id'] = null;
        }
        unset($content['random_voice']);

        return $content;
    }

    private static function rotates(ClozePilotContext $context, array $content, ?bool $hasVariants): bool
    {
        if (isset($content['random_voice'])) {
            return $content['random_voice'];
        }
        $base = self::baseAudioId($context);
        if ($base === null || $base !== ($content['audio_asset_id'] ?? null)) {
            return false;
        }

        return $hasVariants ?? self::query()->where('context_id', $context->id)
            ->where('base_audio_id', $base)->exists();
    }

    public static function baseAudioId(ClozePilotContext $context): ?string
    {
        $content = $context->published_content;
        $base = $content['audio_asset_id'] ?? null;
        if (! is_string($base) || ($content['audio_source'] ?? null) !== 'generated') {
            return null;
        }

        return ($context->bundle['answer']['answerAudio']['id'] ?? null) === $base ? $base : null;
    }
}
