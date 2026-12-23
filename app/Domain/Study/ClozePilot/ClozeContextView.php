<?php

namespace App\Domain\Study\ClozePilot;

final class ClozeContextView
{
    public static function context(ClozePilotContext $context, ?bool $hasVariants = null): array
    {
        $editable = ClozeVoiceVariant::editable($context, $hasVariants);

        return [
            'id' => $context->id, 'targetId' => $context->target_id,
            'revision' => $context->revision, 'editorVersion' => $context->editor_version,
            'draft' => $context->draft === null ? null : $editable,
            'published' => $context->draft === null ? $editable : ClozeContextContent::published($context),
            'bundle' => $context->bundle, 'disabledAt' => $context->disabled_at?->toJSON(),
            'removedAt' => $context->removed_at?->toJSON(),
        ];
    }
}
