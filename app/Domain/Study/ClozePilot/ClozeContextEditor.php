<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Models\Card;
use App\Support\Identifiers\CanonicalUlid;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ClozeContextEditor
{
    // All mutations run inside ClozePilotAccess's owner transaction.
    public function save(ClozePilotContext $context, array $input): ClozePilotContext
    {
        $draft = ClozeContextContent::draft($input);
        $previous = $context->draft ?? ClozeContextContent::published($context);
        $editable = ClozeVoiceVariant::editable($context);
        if ($editable !== null && ClozeContextContent::speechSignature($editable) !== ClozeContextContent::speechSignature($draft)) {
            $draft['audio_asset_id'] = null;
            $draft['audio_text'] = null;
        } elseif (self::keepsRandomRecording($previous, $editable, $draft)) {
            $draft['voice_id'] = $previous['voice_id'];
            $draft['audio_source'] = $previous['audio_source'];
            $draft['random_voice'] = true;
        }
        $draft = [...$draft, ...array_intersect_key($previous ?? [], array_flip(['source_card_id', 'source_revision']))];
        $context->draft = $draft;
        $context->editor_version++;
        $context->saveOrFail();

        return $context;
    }

    private static function keepsRandomRecording(?array $previous, ?array $editable, array $draft): bool
    {
        if (! isset($draft['audio_asset_id']) || $draft['audio_asset_id'] !== ($previous['audio_asset_id'] ?? null)) {
            return false;
        }

        return ! isset($editable['voice_id']) && isset($previous['voice_id']);
    }

    public function publish(ClozePilotTarget $target, ClozePilotContext $context): ClozePilotContext
    {
        $rotate = $context->draft['random_voice'] ?? false;
        $content = [...ClozeContextContent::publish($context->draft ?? []),
            ...array_intersect_key($context->draft ?? [], array_flip(['source_card_id', 'source_revision']))];
        ClozeContextUniqueness::assertDistinct($context, $content);
        $bundle = ClozeContextBundle::make($target->user_id, $content);
        $newlyEnabled = $context->disabled_at !== null;
        ClozeContextEvidenceVersion::update($context, $content);
        $this->archive($context);
        $context->revision++;
        $context->editor_version++;
        $context->bundle = $bundle;
        $context->published_content = $content;
        $context->draft = null;
        $context->disabled_at = null;
        $context->removed_at = null;
        $context->saveOrFail();
        $this->archive($context);
        Card::query()->findOrFail($target->production_card_id)->mediaAssets()
            ->syncWithoutDetaching([strtolower($content['audio_asset_id'])]);
        if ($rotate) {
            app(PrepareClozeVoices::class)->schedule($context, retryMissing: $newlyEnabled);
        }
        // A newly enabled context joins this cycle without resetting other contexts.
        if ($newlyEnabled) {
            ClozePilotRotation::join($target, $context);
        }

        return $context;
    }

    public function disable(ClozePilotContext $context, bool $remove = false): ClozePilotContext
    {
        $context->disabled_at ??= now();
        if ($remove) {
            $context->removed_at ??= now();
        }
        $context->editor_version++;
        $context->saveOrFail();
        self::invalidatePending($context);

        return $context;
    }

    public static function invalidatePending(ClozePilotContext $context): void
    {
        ClozePilotAttempt::query()->where('context_id', $context->id)
            ->whereIn('status', ['started', 'revealed'])->update(['status' => 'stale']);
    }

    public function find(ClozePilotTarget $target, string $id, int $expectedVersion, bool $create = false): ClozePilotContext
    {
        abort_unless(Str::isUlid(trim($id)), 404);
        $id = CanonicalUlid::normalize($id);
        $context = ClozePilotContext::query()->find($id);
        if ($context === null && $create) {
            $context = $this->newContext($target, $id);
        }
        abort_unless($context !== null && $context->target_id === $target->id, 404);
        if ($context->editor_version !== $expectedVersion) {
            throw new ClozePilotConflict('context_changed', 'This context changed. Reload before saving.');
        }

        return $context;
    }

    private function newContext(ClozePilotTarget $target, string $id): ClozePilotContext
    {
        if (ClozePilotContext::query()->where('target_id', $target->id)->count() >= 30) {
            throw ValidationException::withMessages(['contexts' => 'A target supports at most 30 contexts, including removed contexts.']);
        }
        $context = new ClozePilotContext;
        $context->id = $id;
        $context->target_id = $target->id;
        $context->revision = 0;
        $context->editor_version = 0;
        $context->bundle = [];
        $context->disabled_at = now();

        return $context;
    }

    private function archive(ClozePilotContext $context): void
    {
        if ($context->revision === 0 || ClozeContextRevision::query()->where('context_id', $context->id)->where('revision', $context->revision)->exists()) {
            return;
        }
        $revision = new ClozeContextRevision;
        $revision->context_id = $context->id;
        $revision->revision = $context->revision;
        $revision->content = $context->published_content;
        $revision->bundle = $context->bundle;
        $revision->created_at = now();
        $revision->saveOrFail();
    }
}
