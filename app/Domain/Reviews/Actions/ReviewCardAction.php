<?php

namespace App\Domain\Reviews\Actions;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Flashcards\Support\NewCardQueuePosition;
use App\Domain\Reviews\Data\ReviewCardData;
use App\Domain\Reviews\Enums\CardReviewRating;
use App\Domain\Reviews\Exceptions\CardReviewEventConflictException;
use App\Domain\Reviews\Models\CardReviewEvent;
use App\Domain\Reviews\Results\ReviewCardResult;
use App\Domain\Reviews\Support\AppliesLockedCardStudyReview;
use App\Domain\Reviews\Support\CardReviewCardLock;
use App\Domain\Reviews\Support\CardReviewChronology;
use App\Domain\Reviews\Support\CardReviewEventIdentity;
use App\Domain\Reviews\Support\CardReviewStateSnapshot;
use App\Domain\Reviews\Sync\CardReviewEventSyncPayload;
use App\Domain\Study\ClozePilot\ClozePilotReviewGuard;
use App\Domain\Sync\Actions\RecordSyncFeedEntryAction;
use App\Domain\Sync\Data\RecordSyncFeedEntryData;
use App\Domain\Sync\Enums\SyncFeedOperation;
use App\Domain\Sync\Values\SyncMetadata;
use App\Support\Database\IntegrityConstraintViolation;
use App\Support\Identifiers\CanonicalUlid;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

class ReviewCardAction
{
    use AppliesLockedCardStudyReview;

    public function __construct(
        private readonly RecordSyncFeedEntryAction $recordSyncFeedEntry,
        private readonly ?AdvanceCardProgressionAfterReviewAction $advanceCardProgression = null,
        private readonly ?NewCardQueuePosition $newCardQueuePosition = null,
    ) {}

    public function handle(ReviewCardData $data): ReviewCardResult
    {
        $card = $this->validatedCard($data);
        $rating = $this->validatedRating($data);
        $this->assertValidReviewEventId($data);
        $identity = CardReviewEventIdentity::fromReviewCardData($data, $rating);

        $syncMetadata = SyncMetadata::fromNullable(
            clientEventId: $data->clientEventId,
            deviceId: $data->deviceId,
            clientCreatedAt: $data->clientCreatedAt,
        );

        // Resolve common retries before opening a transaction; the catch below covers concurrent inserts.
        $existingResult = $this->existingReviewResult($card, $data, $identity, $syncMetadata);

        if ($existingResult !== null) {
            return $existingResult;
        }

        try {
            return $this->createReview($card, $data, $rating, $syncMetadata);
        } catch (QueryException $exception) {
            return $this->recoverReviewAfterConstraintViolation($exception, $card, $data, $rating);
        }
    }

    private function validatedCard(ReviewCardData $data): Card
    {
        if (! Str::isUlid($data->cardId)) {
            throw new InvalidArgumentException('Card ID must be a valid ULID.');
        }

        $card = $this->findCard($data->cardId);

        if ($card === null) {
            throw new InvalidArgumentException('Card does not exist.');
        }

        return $card;
    }

    private function validatedRating(ReviewCardData $data): CardReviewRating
    {
        if ($data->rating === '') {
            throw new InvalidArgumentException('Review rating is required.');
        }

        $rating = CardReviewRating::tryFrom($data->rating);

        if ($rating === null) {
            throw new InvalidArgumentException('Review rating must be one of: '.implode(', ', CardReviewRating::values()).'.');
        }

        return $rating;
    }

    private function assertValidReviewEventId(ReviewCardData $data): void
    {
        if ($data->id !== null && ! Str::isUlid($data->id)) {
            throw new InvalidArgumentException('Review event ID must be a valid ULID.');
        }
    }

    private function existingReviewResult(
        Card $card,
        ReviewCardData $data,
        CardReviewEventIdentity $identity,
        ?SyncMetadata $syncMetadata,
    ): ?ReviewCardResult {
        $existingReviewEvent = $this->findExistingReviewEventForAttempt($data, $syncMetadata);

        if ($existingReviewEvent === null) {
            return null;
        }

        return ReviewCardResult::existing($this->matchingExistingReviewEvent(
            reviewEvent: $existingReviewEvent,
            identity: $identity,
            card: $card,
        ));
    }

    private function findExistingReviewEventForAttempt(
        ReviewCardData $data,
        ?SyncMetadata $syncMetadata,
    ): ?CardReviewEvent {
        $existingReviewEvent = $syncMetadata === null
            ? null
            : $this->findExistingReviewEvent($syncMetadata);

        if ($existingReviewEvent !== null) {
            return $existingReviewEvent;
        }

        return $data->id === null ? null : $this->findExistingReviewEventById($data->id);
    }

    private function createReview(
        Card $card,
        ReviewCardData $data,
        CardReviewRating $rating,
        ?SyncMetadata $syncMetadata,
    ): ReviewCardResult {
        return DB::transaction(function () use ($card, $data, $rating, $syncMetadata): ReviewCardResult {
            return $this->createReviewWhileLocked($card, $data, $rating, $syncMetadata);
        });
    }

    private function createReviewWhileLocked(
        Card $card,
        ReviewCardData $data,
        CardReviewRating $rating,
        ?SyncMetadata $syncMetadata,
    ): ReviewCardResult {
        [$lockedCard, $progressionOwnerLocked] = $this->lockCardForReview($card);

        // A transport retry may have committed while this request waited for the card lock.
        $identity = CardReviewEventIdentity::fromReviewCardData($data, $rating);
        $existingResult = $this->existingReviewResult($lockedCard, $data, $identity, $syncMetadata);

        if ($existingResult !== null) {
            return $existingResult;
        }

        $this->assertProgressionAvailable($lockedCard, $progressionOwnerLocked);
        ClozePilotReviewGuard::check($lockedCard, $data);

        $reviewEvent = $this->persistReviewEvent($lockedCard, $data, $rating, $syncMetadata);
        $this->recordReviewEventSync($lockedCard, $reviewEvent);
        $this->applyLockedCardStudyReview($lockedCard, $rating, $reviewEvent->reviewed_at, $reviewEvent->id);

        if ($progressionOwnerLocked && AdvanceCardProgressionAfterReviewAction::supports($lockedCard)) {
            $this->advanceCardProgression()->handle(
                $lockedCard,
                $reviewEvent->reviewed_at,
                $reviewEvent->id,
            );
        }

        return ReviewCardResult::created($reviewEvent);
    }

    /**
     * @return array{Card, bool}
     */
    private function lockCardForReview(Card $card): array
    {
        $progressionOwnerLocked = $this->requiresOwnerLock($card);

        if ($progressionOwnerLocked) {
            $this->newCardQueuePosition()->lockOwner($card->ownerUserId());
        }

        $lockedCard = $this->findCardForUpdate((string) $card->getKey());

        if ($lockedCard === null) {
            throw new InvalidArgumentException('Card does not exist.');
        }

        return [$lockedCard, $progressionOwnerLocked];
    }

    private function requiresOwnerLock(Card $card): bool
    {
        return AdvanceCardProgressionAfterReviewAction::supports($card) || $card->cloze_pilot_target_id !== null;
    }

    private function assertProgressionAvailable(Card $lockedCard, bool $progressionOwnerLocked): void
    {
        // Progression metadata may have been added while this request waited.
        // Retry from a fresh preflight so the owner lock is acquired before this card row.
        if (! $progressionOwnerLocked && $this->requiresOwnerLock($lockedCard)) {
            throw CardReviewEventConflictException::retryableConflict();
        }

        if (! $lockedCard->isProgressionAvailable()) {
            throw CardReviewEventConflictException::progressionLocked($lockedCard->ownerUserId());
        }
    }

    private function persistReviewEvent(
        Card $lockedCard,
        ReviewCardData $data,
        CardReviewRating $rating,
        ?SyncMetadata $syncMetadata,
    ): CardReviewEvent {
        $reviewEventId = $data->id === null
            ? strtolower((string) Str::ulid())
            : CanonicalUlid::normalize($data->id);
        $latestReviewEvent = CardReviewChronology::latestForCards([(string) $lockedCard->getKey()])
            ->get((string) $lockedCard->getKey());

        CardReviewChronology::assertCanAppend(
            card: $lockedCard,
            latestReviewedAt: $latestReviewEvent?->reviewed_at,
            latestReviewEventId: $latestReviewEvent?->id,
            candidateReviewedAt: $data->reviewedAt,
            candidateReviewEventId: $reviewEventId,
            candidateHasExplicitId: $data->id !== null,
            candidateHasSyncIdentity: $syncMetadata !== null,
            latestHasSyncIdentity: CardReviewChronology::hasCompleteSyncIdentity($latestReviewEvent),
        );

        $reviewEvent = new CardReviewEvent([
            'card_id' => (string) $lockedCard->getKey(),
            'rating' => $rating,
            'duration_ms' => $data->durationMs,
            'client_event_id' => $data->clientEventId,
            'device_id' => $data->deviceId,
        ]);
        $reviewEvent->setClientTimestamps($data->reviewedAt, $data->clientCreatedAt);
        $reviewEvent->id = $reviewEventId;

        $this->assignReviewSnapshots($reviewEvent, $lockedCard, $rating);
        $this->saveReviewEvent($reviewEvent);
        $reviewEvent->setRelation('card', $lockedCard);

        return $reviewEvent;
    }

    private function recordReviewEventSync(Card $lockedCard, CardReviewEvent $reviewEvent): void
    {
        $this->recordSyncFeedEntry->handle(
            RecordSyncFeedEntryData::fromInput(
                userId: $lockedCard->ownerUserId(),
                domain: CardReviewEventSyncPayload::DOMAIN,
                resourceType: CardReviewEventSyncPayload::RESOURCE_TYPE,
                resourceId: $reviewEvent->id,
                operation: SyncFeedOperation::Create->value,
                payload: CardReviewEventSyncPayload::fromReviewEvent($reviewEvent),
            ),
        );
    }

    private function recoverReviewAfterConstraintViolation(
        QueryException $exception,
        Card $card,
        ReviewCardData $data,
        CardReviewRating $rating,
    ): ReviewCardResult {
        $identity = CardReviewEventIdentity::fromReviewCardData($data, $rating);

        if ($data->id !== null && IntegrityConstraintViolation::matchesPrimaryKey($exception, 'card_review_events')) {
            return $this->recoverReviewById($data->id, $identity, $card);
        }

        return $this->recoverReviewBySyncIdentity($exception, $card, $data, $identity);
    }

    private function recoverReviewById(
        string $reviewEventId,
        CardReviewEventIdentity $identity,
        Card $card,
    ): ReviewCardResult {
        $existingReviewEvent = $this->findExistingReviewEventById($reviewEventId);

        if ($existingReviewEvent !== null) {
            return ReviewCardResult::existing($this->matchingExistingReviewEvent(
                reviewEvent: $existingReviewEvent,
                identity: $identity,
                card: $card,
            ));
        }

        // The race winner disappeared before recovery could map it; ask the client to retry.
        Log::warning('Review event race recovery failed after primary key collision.', [
            'review_event_id' => $reviewEventId,
        ]);

        throw CardReviewEventConflictException::retryableConflict();
    }

    private function recoverReviewBySyncIdentity(
        QueryException $exception,
        Card $card,
        ReviewCardData $data,
        CardReviewEventIdentity $identity,
    ): ReviewCardResult {
        $syncMetadata = SyncMetadata::fromNullable(
            clientEventId: $data->clientEventId,
            deviceId: $data->deviceId,
            clientCreatedAt: $data->clientCreatedAt,
        );

        if ($syncMetadata === null || ! IntegrityConstraintViolation::matches($exception)) {
            throw $exception;
        }

        $existingReviewEvent = $this->findExistingReviewEvent($syncMetadata);

        if ($existingReviewEvent === null) {
            throw $exception;
        }

        return ReviewCardResult::existing($this->matchingExistingReviewEvent(
            reviewEvent: $existingReviewEvent,
            identity: $identity,
            card: $card,
        ));
    }

    private function advanceCardProgression(): AdvanceCardProgressionAfterReviewAction
    {
        return $this->advanceCardProgression
            ?? new AdvanceCardProgressionAfterReviewAction($this->recordSyncFeedEntry);
    }

    private function newCardQueuePosition(): NewCardQueuePosition
    {
        return $this->newCardQueuePosition ?? app(NewCardQueuePosition::class);
    }

    private function findCard(string $cardId): ?Card
    {
        foreach (CanonicalUlid::databaseCandidates($cardId) as $candidate) {
            $card = Card::query()
                ->with('deck')
                ->whereKey($candidate)
                ->first();

            if ($card !== null) {
                return $card;
            }
        }

        return null;
    }

    /**
     * Caller owns the transaction that keeps this row lock through review-event and card-state writes.
     */
    protected function findCardForUpdate(string $cardId): ?Card
    {
        $query = Card::query()
            ->with('deck')
            ->whereKey(CanonicalUlid::databaseCandidates($cardId));

        CardReviewCardLock::apply($query->getQuery());

        return $query->first();
    }

    private function findExistingReviewEvent(SyncMetadata $syncMetadata): ?CardReviewEvent
    {
        return CardReviewEvent::query()
            ->with([
                'card' => fn ($query) => $query->withTrashed(),
                'card.deck' => fn ($query) => $query->withTrashed(),
            ])
            ->where('client_event_id', $syncMetadata->clientEventId)
            ->where('device_id', $syncMetadata->deviceId)
            ->first();
    }

    protected function findExistingReviewEventById(string $id): ?CardReviewEvent
    {
        foreach (CanonicalUlid::databaseCandidates($id) as $candidate) {
            $reviewEvent = CardReviewEvent::query()
                ->with([
                    'card' => fn ($query) => $query->withTrashed(),
                    'card.deck' => fn ($query) => $query->withTrashed(),
                ])
                ->find($candidate);

            if ($reviewEvent !== null) {
                return $reviewEvent;
            }
        }

        return null;
    }

    protected function saveReviewEvent(CardReviewEvent $reviewEvent): void
    {
        $reviewEvent->save();
    }

    private function matchingExistingReviewEvent(
        CardReviewEvent $reviewEvent,
        CardReviewEventIdentity $identity,
        Card $card,
    ): CardReviewEvent {
        $conflictingUserId = $this->ownerIdFor($reviewEvent);

        if (
            $conflictingUserId !== $card->ownerUserId()
            || ! $identity->matchesReviewEvent($reviewEvent)
        ) {
            throw CardReviewEventConflictException::conflict($conflictingUserId);
        }

        return $reviewEvent;
    }

    private function assignReviewSnapshots(CardReviewEvent $reviewEvent, Card $card, CardReviewRating $rating): void
    {
        $reviewEvent->card_state_before = CardReviewStateSnapshot::beforeReview($card);
        $reviewEvent->scheduler_state_before = is_array($card->scheduler_state)
            ? $card->scheduler_state
            : null;
        $reviewEvent->scheduler_state_after = $this->schedulerStateAfterLockedCardStudyReview(
            card: $card,
            rating: $rating,
            reviewedAt: $reviewEvent->reviewed_at,
            reviewEventId: $reviewEvent->id,
        );
    }

    private function ownerIdFor(CardReviewEvent $reviewEvent): int
    {
        $card = $this->cardForConflictResolution($reviewEvent);

        if (! $card->relationLoaded('deck')) {
            throw new LogicException('Review event card deck relation must be eager-loaded for conflict resolution.');
        }

        $ownerId = $card->deck?->user_id;

        if ($ownerId === null) {
            throw new LogicException('Review event card owner could not be resolved.');
        }

        return (int) $ownerId;
    }

    private function cardForConflictResolution(CardReviewEvent $reviewEvent): Card
    {
        if (! $reviewEvent->relationLoaded('card')) {
            throw new LogicException('Review event card relation must be eager-loaded for conflict resolution.');
        }

        $card = $reviewEvent->card;

        if ($card === null) {
            throw new LogicException('Review event card owner could not be resolved.');
        }

        return $card;
    }
}
