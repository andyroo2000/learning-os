<?php

namespace App\Domain\Study\ClozePilot;

final class ClozeContextView
{
    public static function context(ClozePilotContext $context): array
    {
        return [
            'id' => $context->id, 'targetId' => $context->target_id,
            'revision' => $context->revision, 'editorVersion' => $context->editor_version,
            'draft' => $context->draft, 'published' => ClozeContextContent::published($context),
            'bundle' => $context->bundle, 'disabledAt' => $context->disabled_at?->toJSON(),
            'removedAt' => $context->removed_at?->toJSON(),
        ];
    }
}
