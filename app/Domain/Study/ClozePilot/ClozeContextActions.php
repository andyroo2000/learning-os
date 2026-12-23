<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Models\Card;

final class ClozeContextActions
{
    public function __construct(private readonly ClozeContextEditor $editor) {}

    public function handle(ClozePilotTarget $target, string $id, array $data): ClozePilotContext
    {
        $context = $this->editor->find($target, $id, (int) $data['expectedVersion'], in_array($data['action'], ['save', 'copy'], true));

        $result = match ($data['action']) {
            'save' => $this->editor->save($context, $data['content']),
            'publish' => app(PublishClozeContext::class)->handle($target, $context, $data),
            'disable' => $this->editor->disable($context),
            'remove' => $this->editor->disable($context, true),
            'enable' => $this->enable($target, $context),
            'copy' => $this->copy($target, $context, $data),
            'preview' => $this->preview($target, $context, strtolower($data['previewId'])),
        };
        if (in_array($data['action'], ['publish', 'disable', 'remove', 'enable'], true)) {
            app(RefreshClozePolicy::class)->handle($target);
        }

        return $result;
    }

    private function copy(ClozePilotTarget $target, ClozePilotContext $context, array $data): ClozePilotContext
    {
        $source = ClozeContextSource::copy($target->user_id, $data['sourceCardId'], (int) $data['sourceRevision']);
        if (! $data['audioMatchesConfirmed']) {
            $source['audio_asset_id'] = null;
            $source['audio_text'] = null;
        }
        $context = $this->editor->save($context, $source);
        // Explicitly verified source audio belongs to the replacement sentence; it is not stale carried-over audio.
        $context->draft = [...$context->draft, 'source_card_id' => $source['source_card_id'], 'source_revision' => $source['source_revision'],
            'audio_asset_id' => $source['audio_asset_id'], 'audio_text' => $source['audio_text']];
        $context->saveOrFail();
        // Retain a copied recording even if the source is deleted before publication.
        if ($source['audio_asset_id'] !== null) {
            Card::query()->findOrFail($target->production_card_id)->mediaAssets()->syncWithoutDetaching([$source['audio_asset_id']]);
        }

        return $context;
    }

    private function enable(ClozePilotTarget $target, ClozePilotContext $context): ClozePilotContext
    {
        if ($context->revision === 0 || $context->removed_at !== null) {
            throw new ClozePilotConflict('publish_required', 'Publish a complete context before enabling it.');
        }
        if ($context->disabled_at === null) {
            return $context;
        }
        ClozeContextUniqueness::assertDistinct($context, ClozeContextContent::published($context));
        $context->disabled_at = null;
        $context->editor_version++;
        $context->saveOrFail();
        ClozePilotRotation::join($target, $context);
        app(PrepareClozeVoices::class)->resume($context);

        return $context;
    }

    private function preview(ClozePilotTarget $target, ClozePilotContext $context, string $id): ClozePilotContext
    {
        $existing = ClozePilotAttempt::query()->find($id);
        if ($existing !== null) {
            $this->assertPreviewRetry($existing, $context);

            return $context;
        }
        $card = Card::query()->findOrFail($target->production_card_id);
        $attempt = new ClozePilotAttempt;
        $attempt->id = $id;
        $attempt->target_id = $target->id;
        $attempt->card_id = $card->id;
        $attempt->context_id = $context->id;
        $attempt->context_revision = $context->revision;
        $attempt->card_snapshot = ['draft' => $context->draft, 'bundle' => $context->bundle, 'editorVersion' => $context->editor_version];
        $attempt->state_fingerprint = ClozePilotAttempt::fingerprint($card);
        $attempt->status = 'preview';
        ClozeExposure::record($attempt, $target, 'preview');
        $attempt->saveOrFail();

        return $context;
    }

    private function assertPreviewRetry(ClozePilotAttempt $attempt, ClozePilotContext $context): void
    {
        abort_unless($attempt->target_id === $context->target_id, 404);
        $identity = [$attempt->status, $attempt->context_id, $attempt->card_snapshot['editorVersion'] ?? null];
        if ($identity !== ['preview', $context->id, $context->editor_version]) {
            throw new ClozePilotConflict('preview_changed', 'Use a new preview identity for a different context or revision.');
        }
    }
}
