<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\Results\ClozeGeneratedContextResult;
use App\Domain\Study\Services\StudyGeneratedSpeechMedia;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ProcessClozeContextGeneration
{
    public function __construct(
        private readonly ClozePilotAccess $access,
        private readonly GenerateClozeContextContent $generate,
        private readonly StudyGeneratedSpeechMedia $media,
    ) {}

    public function handle(string $id): void
    {
        $generation = ClozeContextGeneration::query()->find($id);
        if ($generation === null || $generation->terminal()) {
            return;
        }
        if (! $this->claim($generation)) {
            return;
        }
        try {
            $result = $this->generate->handle($generation);
            $this->applyOrDiscard($generation, $result);
        } catch (ValidationException) {
            ClozeContextGeneration::query()->whereKey($id)->where('status', 'processing')
                ->update(['status' => 'failed', 'error' => 'Generated content did not match this example. Retry or complete it manually.']);
        } catch (Throwable $error) {
            ClozeContextGeneration::query()->whereKey($id)->where('status', 'processing')->update(['status' => 'queued']);
            throw $error;
        }
    }

    private function claim(ClozeContextGeneration $generation): bool
    {
        try {
            return $this->access->locked($generation->user_id, $generation->target_id, function (ClozePilotTarget $target) use ($generation): bool {
                $generation->refresh();
                $generation->expire();
                if ($generation->terminal()) {
                    return false;
                }
                Card::query()->ownedByActiveDeck($target->user_id)->whereKey($target->production_card_id)->firstOrFail();
                $context = ClozePilotContext::query()->findOrFail($generation->context_id);
                $generation->status = $context->editor_version === $generation->editor_version ? 'processing' : 'stale';
                $generation->saveOrFail();

                return $generation->status === 'processing';
            });
        } catch (ModelNotFoundException) {
            $this->markStale($generation);

            return false;
        }
    }

    private function markStale(ClozeContextGeneration $generation): void
    {
        ClozeContextGeneration::query()->whereKey($generation->id)->whereIn('status', ['queued', 'processing'])->update(['status' => 'stale']);
    }

    private function applyOrDiscard(ClozeContextGeneration $generation, ClozeGeneratedContextResult $result): void
    {
        $applied = false;
        try {
            $applied = $this->access->locked($generation->user_id, $generation->target_id,
                fn (ClozePilotTarget $target): bool => $this->finish($target, $generation, $result));
        } catch (ModelNotFoundException) {
            $this->markStale($generation);
        } finally {
            if (! $applied && $result->media !== null) {
                $this->media->discardIfUnreferenced($result->media);
            }
        }
    }

    private function finish(ClozePilotTarget $target, ClozeContextGeneration $generation, ClozeGeneratedContextResult $result): bool
    {
        $generation->refresh();
        $generation->expire();
        if ($generation->terminal()) {
            return false;
        }
        $context = ClozePilotContext::query()->findOrFail($generation->context_id);
        if ($context->editor_version !== $generation->editor_version) {
            $generation->status = 'stale';
            $generation->saveOrFail();

            return false;
        }
        $allowed = $generation->kind === 'speech' ? ['audio_asset_id', 'audio_text', 'audio_source', 'voice_id'] : ['reading', 'translation'];
        $fields = array_intersect_key($result->fields, array_flip($allowed));
        if ($generation->kind === 'speech') {
            $fields['random_voice'] = $generation->input['random_voice'] ?? false;
        }
        $context->draft = [...($context->draft ?? ClozeContextContent::published($context) ?? []), ...$fields];
        $context->editor_version++;
        $context->saveOrFail();
        if ($result->media !== null) {
            Card::query()->findOrFail($target->production_card_id)->mediaAssets()->syncWithoutDetaching([$result->media->id]);
        }
        $generation->status = 'ready';
        $generation->result = $result->fields;
        $generation->saveOrFail();

        return true;
    }
}
