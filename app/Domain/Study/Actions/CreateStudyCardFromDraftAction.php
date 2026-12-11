<?php

namespace App\Domain\Study\Actions;

use App\Domain\Flashcards\Actions\CreateCardAction;
use App\Domain\Flashcards\Data\CreateCardData;
use App\Domain\Flashcards\Enums\CardSelectionPolicy;
use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Exceptions\CardValidationException;
use App\Domain\Flashcards\Results\CreateCardResult;
use App\Domain\Study\Enums\StudyCardCreationKind;
use App\Domain\Study\Enums\StudyManualCardDraftStatus;
use App\Domain\Study\Exceptions\StudyCardDraftConflictException;
use App\Domain\Study\Exceptions\StudyCardDraftNotFoundException;
use App\Domain\Study\Models\StudyCardDraft;
use App\Domain\Study\Support\CardBookSource;
use App\Domain\Study\Support\StudyCardDraftOwnerLock;
use App\Domain\Study\Support\StudyCardDraftRevision;
use App\Domain\Study\Support\StudyCardImagePrompt;
use App\Domain\Study\Support\StudyCardPayloadText;
use App\Domain\Sync\Enums\SyncFeedOperation;
use App\Support\Identifiers\CanonicalUlid;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

class CreateStudyCardFromDraftAction
{
    public function __construct(
        private readonly ResolveManualStudyDeckAction $resolveManualStudyDeck,
        private readonly CreateCardAction $createCard,
        private readonly RecordStudyCardDraftSyncEntryAction $recordStudyCardDraftSyncEntry,
        private readonly StudyCardDraftOwnerLock $draftOwnerLock,
    ) {}

    public function handle(
        int $userId,
        string $draftId,
        string $cardId,
        ?string $introductionCohortId = null,
        CardSelectionPolicy $selectionPolicy = CardSelectionPolicy::Standard,
        ?DateTimeInterface $priorityUntil = null,
    ): CreateCardResult {
        if ($userId <= 0) {
            throw new LogicException('Study card draft user ID must be a positive integer.');
        }

        $canonicalCardId = CanonicalUlid::normalize($cardId);
        $canonicalDraftId = CanonicalUlid::normalize($draftId);

        if (! Str::isUlid($canonicalDraftId)) {
            throw StudyCardDraftNotFoundException::notFound();
        }

        if (! Str::isUlid($canonicalCardId)) {
            throw CardValidationException::invalidCardId();
        }

        // Keep the draft row locked while the final card content snapshot is derived. The draft
        // remains after commit so clients can retry with the same card ID before deleting it.
        return DB::transaction(function () use (
            $userId,
            $canonicalDraftId,
            $canonicalCardId,
            $introductionCohortId,
            $selectionPolicy,
            $priorityUntil,
        ): CreateCardResult {
            $draft = $this->lockedDraft($userId, $canonicalDraftId, $canonicalCardId);
            [$frontText, $backText] = $this->cardTexts($draft);
            $deck = $this->resolveManualStudyDeck->handle($userId);

            $result = $this->createCard->handle(CreateCardData::fromInput(
                userId: $userId,
                deckId: $deck->id,
                frontText: $frontText,
                backText: $backText,
                cardType: $draft->card_type,
                promptJson: $draft->prompt_json,
                answerJson: $draft->answer_json,
                variantGroupId: $draft->variant_group_id,
                variantSentenceId: $draft->variant_sentence_id,
                variantKind: $draft->variant_kind,
                variantStage: $draft->variant_stage,
                variantStatus: $draft->variant_status,
                variantUnlockedAt: $draft->variant_unlocked_at,
                id: $canonicalCardId,
                introductionCohortId: $introductionCohortId,
                selectionPolicy: $selectionPolicy,
                priorityUntil: $priorityUntil,
            )->withBookSource(CardBookSource::payload($draft))->withLearnSoon((bool) $draft->learn_soon));

            if ($draft->committed_card_id === null) {
                $draft->committed_card_id = $result->card->id;
                StudyCardDraftRevision::advance($draft);
                // Draft commits remain retry markers; card creation and draft state each emit sync entries.
                $draft->saveQuietly();
                $this->recordStudyCardDraftSyncEntry->handle($draft, SyncFeedOperation::Update);
            }

            return $result;
        });
    }

    private function lockedDraft(int $userId, string $draftId, string $cardId): StudyCardDraft
    {
        // Preserve one lock order across draft deletion, commit, and first creation.
        $this->draftOwnerLock->acquire($userId);

        $draft = StudyCardDraft::query()
            ->where('user_id', $userId)
            ->whereKey($draftId)
            ->lockForUpdate()
            ->first();

        if ($draft === null) {
            throw StudyCardDraftNotFoundException::notFound();
        }

        if (! in_array($draft->status, [StudyManualCardDraftStatus::Ready, StudyManualCardDraftStatus::Error], true)) {
            throw StudyCardDraftConflictException::generatingCannotCreateCard();
        }

        if ($draft->committed_card_id !== null
            && CanonicalUlid::normalize((string) $draft->committed_card_id) !== $cardId) {
            throw StudyCardDraftConflictException::alreadyCommitted();
        }

        return $draft;
    }

    /** @return array{string, string} */
    private function cardTexts(StudyCardDraft $draft): array
    {
        $frontText = StudyCardPayloadText::frontText($draft->prompt_json);
        $backText = StudyCardPayloadText::backText($draft->answer_json);

        if ($draft->creation_kind === StudyCardCreationKind::AudioRecognition) {
            // Keep the spoken expression searchable on audio-only cards.
            $frontText ??= $backText ?? throw CardValidationException::missingBackText();
        }

        if ($draft->creation_kind === StudyCardCreationKind::ProductionImage && $draft->card_type === CardType::Production) {
            $frontText ??= StudyCardImagePrompt::fallbackText($draft->user_id, $draft->prompt_json);
        }

        return [
            $frontText ?? throw CardValidationException::missingFrontText(),
            $backText ?? throw CardValidationException::missingBackText(),
        ];
    }
}
