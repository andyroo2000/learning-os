<?php

namespace App\Domain\Study\ClozeOffline;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Flashcards\Sync\CardSyncPayload;
use App\Domain\Reviews\Models\CardReviewEvent;
use App\Domain\Reviews\Sync\CardReviewEventSyncPayload;
use App\Domain\Sync\Actions\RecordSyncFeedEntryAction;
use App\Domain\Sync\Data\RecordSyncFeedEntryData;
use App\Domain\Sync\Enums\SyncFeedOperation;

final class ClozeReconciliationSync
{
    public function __construct(private readonly RecordSyncFeedEntryAction $record) {}

    public function review(Card $card, CardReviewEvent $event, bool $deleted = false): void
    {
        $event->setRelation('card', $card);
        $this->record->handle(RecordSyncFeedEntryData::fromInput(
            userId: $card->ownerUserId(), domain: CardReviewEventSyncPayload::DOMAIN,
            resourceType: CardReviewEventSyncPayload::RESOURCE_TYPE, resourceId: $event->id,
            operation: $deleted ? SyncFeedOperation::Delete->value : SyncFeedOperation::Update->value,
            payload: CardReviewEventSyncPayload::fromReviewEvent($event, $deleted ? now() : null),
        ));
    }

    public function card(Card $card): void
    {
        $this->record->handle(RecordSyncFeedEntryData::fromInput(
            userId: $card->ownerUserId(), domain: CardSyncPayload::DOMAIN,
            resourceType: CardSyncPayload::RESOURCE_TYPE, resourceId: $card->id,
            operation: SyncFeedOperation::Update->value, payload: CardSyncPayload::fromCard($card),
        ));
    }
}
