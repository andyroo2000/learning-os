<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Media\Models\MediaAsset;
use App\Domain\Study\Support\StudyCardGenerationDefaults;

final class ClozeVoiceSelection
{
    /**
     * Choose once, inside the owner lock. The attempt or lease stores the result,
     * so a replay never picks again or waits on a speech provider.
     *
     * @param  iterable<ClozePilotContext>  $contexts
     * @return array<string,array> Answers keyed by context ID.
     */
    public static function answers(ClozePilotTarget $target, iterable $contexts): array
    {
        [$answers, $bases, $voices] = self::published($contexts);
        $variants = self::ready($target, $bases);
        if ($variants === []) {
            return $answers;
        }
        $previous = self::previousVoices($target);
        $last = $previous[array_key_first($previous)] ?? null;
        $chosen = [];
        foreach ($variants as $id => $tracks) {
            $pool = [$voices[$id] => $answers[$id]['answerAudio']] + $tracks;
            $voice = self::choose($pool, $previous[$id] ?? null, $last, $chosen);
            $answers[$id]['answerAudio'] = $pool[$voice];
            if ($voice !== '') {
                $answers[$id]['answerAudioVoiceId'] = $voice;
            }
            $chosen[$voice] = true;
        }

        return $answers;
    }

    private static function published(iterable $contexts): array
    {
        $answers = $bases = $voices = [];
        foreach ($contexts as $context) {
            $answers[$context->id] = $context->bundle['answer'];
            $base = ClozeVoiceVariant::baseAudioId($context);
            if ($base === null) {
                continue;
            }
            $bases[$context->id] = $base;
            $voices[$context->id] = $context->published_content['voice_id'] ?? '';
            if ($voices[$context->id] !== '') {
                $answers[$context->id]['answerAudioVoiceId'] = $voices[$context->id];
            }
        }

        return [$answers, $bases, $voices];
    }

    private static function ready(ClozePilotTarget $target, array $bases): array
    {
        if ($bases === []) {
            return [];
        }
        $assets = MediaAsset::query()->join('cloze_voice_variants as v', 'v.media_asset_id', '=', 'media_assets.id')
            ->where('media_assets.user_id', $target->user_id)->where('media_assets.mime_type', 'like', 'audio/%')
            ->whereIn('v.context_id', array_keys($bases))->whereIn('v.base_audio_id', $bases)
            ->whereIn('v.voice_id', StudyCardGenerationDefaults::VOICE_IDS)
            ->orderBy('v.context_id')->orderBy('v.voice_id')
            ->get(['media_assets.id', 'media_assets.original_filename', 'media_assets.path', 'v.context_id', 'v.base_audio_id', 'v.voice_id']);
        $tracks = [];
        foreach ($assets as $asset) {
            if ($bases[$asset->context_id] === $asset->base_audio_id && $asset->id !== $asset->base_audio_id) {
                $tracks[$asset->context_id][$asset->voice_id] = ClozeContextBundle::audioReference($asset, 'generated');
            }
        }

        return $tracks;
    }

    private static function previousVoices(ClozePilotTarget $target): array
    {
        // Limit the history read to one frozen answer per sibling, even for a full offline lease.
        $latest = ClozePilotAttempt::query()->where('target_id', $target->id)->where('card_id', $target->production_card_id)
            ->whereNotNull('context_id')->where('status', '!=', 'preview')
            ->orderByDesc('exposed_at')->orderByDesc('id')->groupLimit(1, 'context_id')
            ->get(['id', 'exposed_at', 'context_id', 'card_snapshot'])
            ->sortBy([['exposed_at', 'desc'], ['id', 'desc']]);
        $legacy = $latest->filter(fn ($attempt): bool => ! isset($attempt->card_snapshot['answer']['answerAudioVoiceId']));
        $originals = ClozePilotContext::query()->where('target_id', $target->id)
            ->whereIn('id', $legacy->pluck('context_id'))->get(['id', 'published_content'])->keyBy('id');
        $previous = [];
        foreach ($latest as $attempt) {
            $id = $attempt->context_id;
            $answer = $attempt->card_snapshot['answer'] ?? [];
            if (isset($answer['answerAudioVoiceId'])) {
                $previous[$id] = $answer['answerAudioVoiceId'];

                continue;
            }
            // Even an older sibling snapshot identifies the exact published recording.
            $content = $originals->get($id)?->published_content;
            if (isset($content['voice_id'], $content['audio_asset_id']) && $content['audio_asset_id'] === ($answer['answerAudio']['id'] ?? null)) {
                $previous[$id] = $content['voice_id'];
            }
        }

        return $previous;
    }

    private static function choose(array $pool, ?string $previous, ?string $last, array $chosen): string
    {
        // With only two recordings, avoiding the same example's last voice wins.
        if ($previous !== null && count($pool) > 1) {
            unset($pool[$previous]);
        }
        if ($last !== null && count($pool) > 1) {
            unset($pool[$last]);
        }

        return array_rand(array_diff_key($pool, $chosen) ?: $pool);
    }
}
