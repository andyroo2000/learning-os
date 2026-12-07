<?php

namespace App\Domain\Study\ClozeOffline;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Reviews\Models\CardReviewEvent;
use App\Domain\Reviews\Support\CardReviewStateSnapshot;
use App\Domain\Study\ClozeIntroduction\ClozeIntroductionReservation;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use Illuminate\Support\Carbon;

final class ClozeOfflineReviewEligibility
{
    public static function reason(ClozeOfflineLease $lease, ClozePilotTarget $target, Card $card, ClozePilotAttempt $attempt): ?string
    {
        $prepared = collect($lease->snapshot['cards'])->firstWhere('id', $card->id);
        $availability = collect($lease->snapshot['target']['cards'] ?? [])->firstWhere('id', $card->id);
        if ($prepared === null || $availability === null) {
            return 'stale_bundle';
        }
        if (! self::validContent($prepared, $card, $attempt)) {
            return 'stale_content';
        }
        if ($lease->snapshot['target']['policyVersion'] !== $target->policy_version) {
            return 'policy_changed';
        }
        $available = $availability['availableAt'];
        if ($available === null || Carbon::parse($available)->gt($attempt->shown_at)) {
            return 'not_available';
        }

        $later = ClozePilotAttempt::query()->where('target_id', $target->id)->where('status', 'graded')
            ->where('reviewed_at', '>=', $attempt->shown_at)->exists();
        if ($later) {
            return 'concurrent_review';
        }

        return self::scheduleReason($lease, $card, $attempt, $prepared['schedule']);
    }

    private static function validContent(array $prepared, Card $card, ClozePilotAttempt $attempt): bool
    {
        return $prepared['contentRevision'] === $card->content_revision && self::validContext($attempt);
    }

    private static function validContext(ClozePilotAttempt $attempt): bool
    {
        if ($attempt->context_id === null) {
            return true;
        }
        $context = ClozePilotContext::query()->find($attempt->context_id);

        return $context !== null && $context->disabled_at === null && $context->evidence_version === $attempt->evidence_version;
    }

    private static function scheduleReason(ClozeOfflineLease $lease, Card $card, ClozePilotAttempt $attempt, array $expected): ?string
    {
        $reviews = CardReviewEvent::query()->where('card_id', $card->id)->where('reviewed_at', '>=', $lease->issued_at)
            ->orderBy('reviewed_at')->orderBy('id')->get();
        // Canonical cloze reviews deliberately use their attempt ULID as the review-event identity.
        $owned = ClozePilotAttempt::query()->where('offline_lease_id', $lease->id)->whereIn('id', $reviews->modelKeys())->pluck('id');
        if ($owned->count() !== $reviews->count()) {
            return 'concurrent_review';
        }
        foreach ($reviews as $review) {
            if ($review->reviewed_at->gte($attempt->shown_at) || ! ClozeScheduleValue::same($review->card_state_before, $expected)) {
                return 'concurrent_review';
            }
            $expected = ClozeScheduleTransition::recordedAfter($expected, $review->scheduler_state_after, $review->rating->value, $review->reviewed_at);
        }

        return self::currentScheduleReason($lease, $card, $attempt, $expected);
    }

    private static function currentScheduleReason(ClozeOfflineLease $lease, Card $card, ClozePilotAttempt $attempt, array $expected): ?string
    {
        if ($attempt->initial_learning && $expected['study_status'] !== 'new') {
            return 'lesson_requires_new_card';
        }
        if (! ClozeScheduleValue::same(CardReviewStateSnapshot::beforeReview($card), $expected)) {
            return 'manual_state_changed';
        }
        if ($expected['study_status'] === 'new' && ! ClozeIntroductionReservation::allows($lease, $attempt)) {
            return 'new_card_requires_reservation';
        }
        if ($card->due_at !== null && $card->due_at->gt($attempt->shown_at)) {
            return 'not_due';
        }

        return null;
    }
}
