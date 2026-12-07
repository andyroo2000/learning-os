<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Flashcards\Support\NewCardQueuePosition;
use App\Domain\Flashcards\Sync\CardSyncPayload;
use App\Domain\Media\Models\MediaAsset;
use App\Domain\Sync\Actions\RecordSyncFeedEntryAction;
use App\Domain\Sync\Data\RecordSyncFeedEntryData;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class EnrollClozePilot
{
    public function handle(int $userId, array $input): ClozePilotTarget
    {
        $data = ClozePilotDefinition::validate($input);

        return DB::transaction(function () use ($userId, $data): ClozePilotTarget {
            app(NewCardQueuePosition::class)->lockOwner($userId);
            $existing = ClozePilotTarget::query()->find($data['id']);
            $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
            if ($existing !== null) {
                abort_unless($existing->user_id === $userId, 404);
                if ($existing->definition_hash !== $hash) {
                    throw new ClozePilotConflict('definition_changed', 'This target ID has a different definition.');
                }

                return $existing;
            }

            $this->assertUnusedContextIds($data['contexts']);
            $cards = $this->cards($userId, $data);
            $target = new ClozePilotTarget;
            foreach (['id', 'label', 'sense', 'time_zone', 'production_card_id'] as $key) {
                $target->{$key} = $data[$key];
            }
            $target->user_id = $userId;
            $target->definition_hash = $hash;
            $target->saveOrFail();
            foreach ($data['contexts'] as $context) {
                $this->publishContext($target, $context, $cards->get($target->production_card_id));
            }
            foreach ($cards as $card) {
                $this->enrollCard($card, $target);
            }

            return $target;
        });
    }

    private function cards(int $userId, array $data): Collection
    {
        $ids = [$data['production_card_id'], ...$data['recognition_card_ids']];
        $cards = Card::query()->ownedByActiveDeck($userId)->whereIn('cards.id', $ids)
            ->orderBy('cards.id')->lockForUpdate()->get()->keyBy('id');
        abort_unless($cards->count() === count($ids), 404);
        foreach ($cards as $card) {
            $expectedType = $card->id === $data['production_card_id'] ? CardType::Cloze : CardType::Recognition;
            $this->assertFreshCard($card, $expectedType);
        }

        return $cards;
    }

    private function assertUnusedContextIds(array $contexts): void
    {
        if (ClozePilotContext::query()->whereIn('id', array_column($contexts, 'id'))->exists()) {
            throw ValidationException::withMessages(['contexts' => 'Choose unused context IDs.']);
        }
    }

    private function assertFreshCard(Card $card, CardType $expectedType): void
    {
        $hasMetadata = array_filter([
            $card->variant_group_id, $card->variant_status, $card->cloze_pilot_target_id,
            $card->introduced_at, $card->last_reviewed_at, $card->scheduler_state,
            $card->book_pile_id, $card->introduction_cohort_id,
        ], fn ($value): bool => $value !== null) !== [];
        $hasHistory = $card->reviewEvents()->exists();
        if ($hasMetadata || $hasHistory) {
            throw ValidationException::withMessages(['cards' => 'The pilot requires fresh, ungrouped cards without study history or book activation.']);
        }
        if ($card->card_type !== $expectedType || $card->study_status !== CardStudyStatus::New) {
            throw ValidationException::withMessages(['cards' => 'Choose a new cloze anchor and new recognition siblings.']);
        }
    }

    private function publishContext(ClozePilotTarget $target, array $data, Card $card): void
    {
        $audio = MediaAsset::query()->where('user_id', $target->user_id)->findOrFail($data['audio_asset_id']);
        if (! str_starts_with($audio->mime_type, 'audio/') || ! Storage::disk($audio->disk)->exists($audio->path)) {
            throw ValidationException::withMessages(['contexts' => 'Each published context needs a ready audio asset.']);
        }
        $context = new ClozePilotContext;
        $context->id = $data['id'];
        $context->target_id = $target->id;
        $context->bundle = [
            'prompt' => ['clozeText' => $data['cloze_text']],
            'answer' => [
                'expression' => $data['answer_text'], 'meaning' => $target->sense,
                'restoredText' => $data['sentence'], 'restoredTextReading' => $data['reading'],
                'sentenceEn' => $data['translation'],
                'answerAudio' => [
                    'id' => $audio->id, 'filename' => $audio->original_filename ?? basename($audio->path),
                    'url' => '/api/media-assets/'.$audio->id.'/content',
                    'mediaKind' => 'audio', 'source' => 'imported',
                ],
            ],
        ];
        $context->saveOrFail();
        // Retain media with the production anchor, independently of the source card.
        $card->mediaAssets()->syncWithoutDetaching([$audio->id]);
    }

    private function enrollCard(Card $card, ClozePilotTarget $target): void
    {
        $card->cloze_pilot_target_id = $target->id;
        $card->saveOrFail();
        app(RecordSyncFeedEntryAction::class)->handle(RecordSyncFeedEntryData::fromInput(
            userId: $target->user_id, domain: CardSyncPayload::DOMAIN,
            resourceType: CardSyncPayload::RESOURCE_TYPE, resourceId: $card->id,
            operation: 'update', payload: CardSyncPayload::fromCard($card),
        ));
    }
}
