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
        $generation->status = 'processing';
        $generation->saveOrFail();
        try {
            $result = $this->generate->handle($generation);
            $this->applyOrDiscard($generation, $result);
        } catch (ValidationException) {
            ClozeContextGeneration::query()->whereKey($id)->where('status', 'processing')
                ->update(['status' => 'failed', 'error' => 'Generated content did not match this example. Retry or complete it manually.']);
        } catch (ModelNotFoundException) {
            ClozeContextGeneration::query()->whereKey($id)->where('status', 'processing')->update(['status' => 'stale']);
        } catch (Throwable $error) {
            ClozeContextGeneration::query()->whereKey($id)->where('status', 'processing')->update(['status' => 'queued']);
            throw $error;
        }
    }

    private function applyOrDiscard(ClozeContextGeneration $generation, ClozeGeneratedContextResult $result): void
    {
        $applied = false;
        try {
            $applied = $this->access->locked($generation->user_id, $generation->target_id,
                fn (ClozePilotTarget $target): bool => $this->finish($target, $generation, $result));
        } finally {
            if (! $applied && $result->media !== null) {
                $this->media->discardIfUnreferenced($result->media);
            }
        }
    }

    private function finish(ClozePilotTarget $target, ClozeContextGeneration $generation, ClozeGeneratedContextResult $result): bool
    {
        $generation->refresh();
        if ($generation->terminal()) {
            return false;
        }
        $context = ClozePilotContext::query()->findOrFail($generation->context_id);
        if ($context->editor_version !== $generation->editor_version) {
            $generation->status = 'stale';
            $generation->saveOrFail();

            return false;
        }
        $context->draft = [...($context->draft ?? ClozeContextContent::published($context) ?? []), ...$result->fields];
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
