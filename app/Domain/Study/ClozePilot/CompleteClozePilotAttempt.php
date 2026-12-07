<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Reviews\Actions\ReviewCardAction;
use App\Domain\Reviews\Data\ReviewCardData;
use App\Domain\Reviews\Models\CardReviewEvent;
use App\Support\Identifiers\CanonicalUlid;
use Illuminate\Support\Str;

final class CompleteClozePilotAttempt
{
    public function handle(ClozePilotTarget $target, string $attemptId, string $action): ClozePilotAttempt
    {
        abort_unless(Str::isUlid(trim($attemptId)), 404);
        $cards = ClozePilotCards::forTarget($target, true)->keyBy('id');
        $attempt = ClozePilotAttempt::query()->where('target_id', $target->id)
            ->whereKey(CanonicalUlid::normalize($attemptId))->firstOrFail();
        if ($this->isRetry($attempt, $action)) {
            return $attempt;
        }
        $card = $cards->get($attempt->card_id);
        if ($card === null || $attempt->state_fingerprint !== ClozePilotAttempt::fingerprint($card)) {
            throw new ClozePilotConflict('stale_attempt', 'The card changed. Start a new attempt.');
        }
        if (! in_array($attempt->status, ['started', 'revealed'], true)) {
            throw new ClozePilotConflict('closed_attempt', 'This attempt is already closed.');
        }

        match ($action) {
            'reveal' => $this->reveal($attempt),
            'report' => $this->report($attempt),
            'bury' => $this->bury($attempt, $target),
            default => $this->grade($attempt, $action),
        };

        return $attempt;
    }

    private function isRetry(ClozePilotAttempt $attempt, string $action): bool
    {
        if ($attempt->status === 'graded') {
            if ($attempt->grade !== $action || ! CardReviewEvent::query()->whereKey($attempt->id)->exists()) {
                throw new ClozePilotConflict('closed_attempt', 'This attempt was graded or undone. Start again.');
            }

            return true;
        }

        return ($action === 'report' && $attempt->status === 'reported')
            || ($action === 'bury' && $attempt->status === 'buried');
    }

    private function reveal(ClozePilotAttempt $attempt): void
    {
        if ($attempt->status === 'revealed') {
            return;
        }
        $attempt->status = 'revealed';
        $attempt->revealed_at ??= now();
        $attempt->exposed_at = now();
        $attempt->saveOrFail();
    }

    private function report(ClozePilotAttempt $attempt): void
    {
        if ($attempt->context_id === null) {
            throw new ClozePilotConflict('no_context', 'This attempt has no cloze context to report.');
        }
        $context = ClozePilotContext::query()->findOrFail($attempt->context_id);
        $context->disabled_at = now();
        $context->editor_version++;
        $context->saveOrFail();
        ClozeContextEditor::invalidatePending($context);
        $attempt->status = 'reported';
        $attempt->exposed_at = now();
        $attempt->saveOrFail();
    }

    private function bury(ClozePilotAttempt $attempt, ClozePilotTarget $target): void
    {
        $attempt->status = 'buried';
        $attempt->buried_until = now()->setTimezone($target->time_zone)->addDay()->startOfDay()->utc();
        $attempt->saveOrFail();
    }

    private function grade(ClozePilotAttempt $attempt, string $grade): void
    {
        if ($attempt->status !== 'revealed' || ! in_array($grade, ['again', 'hard', 'good', 'easy'], true)) {
            throw new ClozePilotConflict('reveal_required', 'Reveal the answer before grading.');
        }
        $attempt->grade = $grade;
        $attempt->reviewed_at = now();
        $attempt->exposed_at = $attempt->reviewed_at;
        $attempt->status = 'grading';
        $attempt->saveOrFail();
        app(ReviewCardAction::class)->handle(ReviewCardData::fromInput(
            cardId: $attempt->card_id, rating: $grade,
            reviewedAt: $attempt->reviewed_at, id: $attempt->id,
        ));
        $attempt->status = 'graded';
        $attempt->saveOrFail();
    }
}
