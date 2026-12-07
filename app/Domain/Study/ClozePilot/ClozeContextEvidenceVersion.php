<?php

namespace App\Domain\Study\ClozePilot;

final class ClozeContextEvidenceVersion
{
    public static function update(ClozePilotContext $context, array $content): void
    {
        $previous = ClozeContextContent::published($context);
        if ($previous !== null && self::signature($previous) !== self::signature($content)) {
            $context->evidence_version++;
        }
    }

    private static function signature(array $content): string
    {
        return hash('sha256', json_encode([
            $content['sentence'], $content['blank_start'], $content['blank_length'],
            mb_substr($content['sentence'], $content['blank_start'], $content['blank_length']),
            $content['cue'] ?? null, $content['accepted_answers'] ?? [],
        ], JSON_THROW_ON_ERROR));
    }
}
