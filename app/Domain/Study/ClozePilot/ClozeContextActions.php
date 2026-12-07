<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Models\Card;

final class ClozeContextActions
{
    public function __construct(private readonly ClozeContextEditor $editor) {}

    public function handle(ClozePilotTarget $target, string $id, array $data): ClozePilotContext
    {
        $context = $this->editor->find($target, $id, (int) $data['expectedVersion'], in_array($data['action'], ['save', 'copy'], true));

        return match ($data['action']) {
            'save' => $this->editor->save($context, $data['content']),
            'publish' => $this->editor->publish($target, $context),
            'disable' => $this->editor->disable($context),
            'remove' => $this->editor->disable($context, true),
            'enable' => $this->enable($context),
            'copy' => $this->copy($target, $context, $data),
            'preview' => $this->preview($target, $context),
        };
    }

    private function copy(ClozePilotTarget $target, ClozePilotContext $context, array $data): ClozePilotContext
    {
        $source = ClozeContextSource::copy($target->user_id, $data['sourceCardId'], (int) $data['sourceRevision']);
        if (! $data['audioMatchesConfirmed']) {
            $source['audio_asset_id'] = null;
            $source['audio_text'] = null;
        }
        $context = $this->editor->save($context, $source);
        $context->draft = [...$context->draft, 'source_card_id' => $source['source_card_id'], 'source_revision' => $source['source_revision']];
        $context->saveOrFail();
        // Retain a copied recording even if the source is deleted before publication.
        if ($source['audio_asset_id'] !== null) {
            Card::query()->findOrFail($target->production_card_id)->mediaAssets()->syncWithoutDetaching([$source['audio_asset_id']]);
        }

        return $context;
    }

    private function enable(ClozePilotContext $context): ClozePilotContext
    {
        if ($context->revision === 0 || $context->removed_at !== null) {
            throw new ClozePilotConflict('publish_required', 'Publish a complete context before enabling it.');
        }
        $context->disabled_at = null;
        $context->editor_version++;
        $context->saveOrFail();

        return $context;
    }

    private function preview(ClozePilotTarget $target, ClozePilotContext $context): ClozePilotContext
    {
        $card = Card::query()->findOrFail($target->production_card_id);
        $attempt = new ClozePilotAttempt;
        $attempt->target_id = $target->id;
        $attempt->card_id = $card->id;
        $attempt->context_id = $context->id;
        $attempt->context_revision = $context->revision;
        $attempt->card_snapshot = ['draft' => $context->draft, 'bundle' => $context->bundle];
        $attempt->state_fingerprint = ClozePilotAttempt::fingerprint($card);
        $attempt->status = 'preview';
        $attempt->exposed_at = now();
        $attempt->saveOrFail();

        return $context;
    }
}
