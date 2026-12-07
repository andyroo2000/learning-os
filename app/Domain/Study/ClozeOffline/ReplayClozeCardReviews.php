<?php

namespace App\Domain\Study\ClozeOffline;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Reviews\Models\CardReviewEvent;
use App\Domain\Reviews\Support\CardReviewStateRestorer;
use App\Domain\Reviews\Support\CardReviewStateSnapshot;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use Illuminate\Support\Collection;

final class ReplayClozeCardReviews
{
    public function __construct(private readonly ClozeReconciliationSync $sync) {}

    public function handle(Card $card, Collection $reviews, Collection $attempts): void
    {
        if ($reviews->isEmpty()) {
            return;
        }
        $events = $reviews->map(fn (CardReviewEvent $review): array => $this->event($review, $attempts->get($review->id)))->all();
        $result = ClozeCardTimeline::replay($events[0]['before'], $events, [], CardReviewStateSnapshot::beforeReview($card));
        foreach ($reviews as $review) {
            $event = $result['events'][$review->id];
            $this->persist($card, $review, $event, $attempts->get($review->id));
        }
        if (! ClozeScheduleValue::same(CardReviewStateSnapshot::beforeReview($card), $result['state'])) {
            CardReviewStateRestorer::restore($card, $result['state']);
            $card->saveOrFail();
            $this->sync->card($card);
        }
    }

    private function event(CardReviewEvent $review, ?ClozePilotAttempt $attempt): array
    {
        return ['id' => $review->id, 'at' => $review->reviewed_at->toJSON(), 'rating' => $review->rating->value,
            'cap' => ($attempt?->interval_cap['days'] ?? null) === 7,
            'qualifies' => $attempt === null || (! $attempt->primed && ! $attempt->practice),
            'before' => $review->card_state_before,
            'after' => ClozeScheduleTransition::recordedAfter($review->card_state_before,
                $review->scheduler_state_after, $review->rating->value, $review->reviewed_at)];
    }

    private function persist(Card $card, CardReviewEvent $review, array $event, ?ClozePilotAttempt $attempt): void
    {
        // Ordinary reviews have no cloze attempt and always qualify; only a known cloze attempt can be invalidated.
        if (! $event['qualifies']) {
            // Preserve the original canonical snapshots on the attempt before emitting the tombstone.
            $attempt->reconciled_review = $review->getAttributes();
            $attempt->saveOrFail();
            $this->sync->review($card, $review, true);
            $review->delete();

            return;
        }
        $review->card_state_before = $event['before'];
        $review->scheduler_state_before = $event['before']['scheduler_state'];
        $review->scheduler_state_after = $event['after']['scheduler_state'];
        if ($review->isDirty()) {
            $review->saveOrFail();
            $this->sync->review($card, $review);
        }
    }
}
