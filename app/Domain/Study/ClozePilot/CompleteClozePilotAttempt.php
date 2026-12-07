<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Reviews\Models\CardReviewEvent;
use App\Support\Identifiers\CanonicalUlid;
use Illuminate\Support\Str;

final class CompleteClozePilotAttempt
{
    public function __construct(private readonly GradeClozeAttempt $grade) {}

    public function handle(ClozePilotTarget $target, string $attemptId, string $action): ClozePilotAttempt
    {
        abort_unless(Str::isUlid(trim($attemptId)), 404);
        $cards = ClozePilotCards::forTarget($target, true)->keyBy('id');
        $attempt = ClozePilotAttempt::query()->where('target_id', $target->id)
            ->whereKey(CanonicalUlid::normalize($attemptId))->firstOrFail();
        $this->assertOnlineAttempt($attempt);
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
            'reveal' => $this->reveal($attempt, $target),
            'report' => $this->report($attempt, $target),
            'bury' => $this->bury($attempt, $target),
            default => $this->grade->handle($attempt, $target, $action),
        };

        return $attempt;
    }

    private function assertOnlineAttempt(ClozePilotAttempt $attempt): void
    {
        if ($attempt->offline_lease_id !== null) {
            throw new ClozePilotConflict('offline_attempt', 'Complete this prepared attempt through offline sync.');
        }
    }

    private function isRetry(ClozePilotAttempt $attempt, string $action): bool
    {
        if ($attempt->status === 'practice' && $attempt->grade === $action) {
            return true;
        }
        if ($attempt->status === 'graded') {
            return $this->gradedRetry($attempt, $action);
        }

        return ($action === 'report' && $attempt->status === 'reported')
            || ($action === 'bury' && $attempt->status === 'buried');
    }

    private function gradedRetry(ClozePilotAttempt $attempt, string $action): bool
    {
        if ($attempt->grade !== $action || ! CardReviewEvent::query()->whereKey($attempt->id)->exists()) {
            throw new ClozePilotConflict('closed_attempt', 'This attempt was graded or undone. Start again.');
        }

        return true;
    }

    private function reveal(ClozePilotAttempt $attempt, ClozePilotTarget $target): void
    {
        if ($attempt->status === 'revealed') {
            return;
        }
        $attempt->status = 'revealed';
        $attempt->revealed_at ??= now();
        ClozeExposure::record($attempt, $target, 'reveal');
        $attempt->saveOrFail();
    }

    private function report(ClozePilotAttempt $attempt, ClozePilotTarget $target): void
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
        ClozeExposure::record($attempt, $target, 'report');
        $attempt->saveOrFail();
        app(RefreshClozePolicy::class)->handle($target);
    }

    private function bury(ClozePilotAttempt $attempt, ClozePilotTarget $target): void
    {
        $attempt->status = 'buried';
        $attempt->buried_until = now()->setTimezone($target->time_zone)->addDay()->startOfDay()->utc();
        $attempt->saveOrFail();
    }
}
