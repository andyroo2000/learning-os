<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\ClozeIntroduction\ClozeLessonAuthorization;
use App\Domain\Study\ClozeIntroduction\ClozeLessonScopeInput;
use Illuminate\Support\Collection;

final class BeginClozePilotAttempt
{
    public function handle(ClozePilotTarget $target, ?string $cardId = null, bool $lesson = false, array $scope = []): ?ClozePilotAttempt
    {
        $scope = ClozeLessonScopeInput::validate($scope);
        abort_if($lesson && $cardId === null, 422, 'Choose a card for the introduction lesson.');
        $cards = ClozePilotCards::forTarget($target, true)->keyBy('id');
        if ($cardId !== null) {
            abort_unless($cards->has($cardId), 404);
        }
        $pending = $this->resume($target, $cards, $cardId);
        if ($pending !== null) {
            return $this->resumed($pending, $cardId, $lesson);
        }
        $selection = $cardId === null ? $cards : $cards->only([$cardId]);
        $card = ClozePilotCards::due($target, $selection);
        if ($card === null) {
            return null;
        }

        if ($lesson) {
            $this->authorizeLesson($target, $card, $scope);
        }

        return $this->create($target, $card, $lesson);
    }

    private function resumed(ClozePilotAttempt $pending, ?string $cardId, bool $lesson): ?ClozePilotAttempt
    {
        if ($cardId !== null && $pending->card_id !== $cardId) {
            return null;
        }
        if ($cardId !== null && (bool) $pending->initial_learning !== $lesson) {
            throw new ClozePilotConflict('attempt_mode_changed', 'Finish or close the existing attempt before changing its lesson mode.');
        }

        return $pending;
    }

    private function authorizeLesson(ClozePilotTarget $target, Card $card, array $scope): void
    {
        if ($card->study_status !== CardStudyStatus::New) {
            throw new ClozePilotConflict('lesson_requires_new_card', 'Only a new card can begin an introduction lesson.');
        }
        if (! ClozeLessonAuthorization::allows($card, $target->user_id, $scope, now())) {
            throw new ClozePilotConflict('introduction_unavailable', 'This card is not available in the selected new-card queue.');
        }
    }

    private function create(ClozePilotTarget $target, Card $card, bool $lesson): ClozePilotAttempt
    {
        $context = $card->id === $target->production_card_id
            ? app(ClozePilotRotation::class)->next($target, $card) : null;
        $attempt = new ClozePilotAttempt;
        $attempt->target_id = $target->id;
        $attempt->card_id = $card->id;
        $attempt->context_id = $context?->id;
        $attempt->context_revision = $context?->revision;
        $attempt->card_snapshot = ClozeAttemptPresentation::snapshot($target, $card, $context);
        $attempt->state_fingerprint = ClozePilotAttempt::fingerprint($card);
        $attempt->status = 'started';
        $attempt->initial_learning = $lesson;
        $attempt->evidence_version = $context?->evidence_version;
        ClozeExposure::begin($attempt, $target, $card);
        $attempt->saveOrFail();
        if ($context !== null && $target->production_activated_at === null) {
            $target->production_activated_at = now();
            $target->saveOrFail();
        }

        return $attempt;
    }

    private function resume(ClozePilotTarget $target, Collection $cards, ?string $cardId): ?ClozePilotAttempt
    {
        $pending = ClozePilotAttempt::query()->where('target_id', $target->id)
            ->whereNull('offline_lease_id')->whereIn('status', ['started', 'revealed'])->where('practice', false)->orderBy('id')->first();
        if ($pending === null) {
            return null;
        }
        $card = $cards->get($pending->card_id);
        if ($card === null || $pending->state_fingerprint !== ClozePilotAttempt::fingerprint($card)) {
            $pending->status = 'stale';
            $pending->saveOrFail();

            return null;
        }
        if ($cardId !== null && $pending->card_id !== $cardId) {
            return $pending;
        }
        // Resuming displays the same frozen context, but is a fresh exposure.
        $pending->primed = $pending->primed || ClozeExposure::interveningPreview($pending);
        ClozeExposure::record($pending, $target);
        $pending->saveOrFail();

        return $pending;
    }
}
