<?php

namespace App\Domain\Study\ClozeQueue;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\ClozePilot\ClozePilotAvailabilitySnapshot;
use App\Domain\Study\ClozePilot\ClozePilotEligibility;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozePilot\ClozeSourceAvailability;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** A single grouped read feeds every queue/count calculation for this selection. */
final class ClozeQueueSnapshot
{
    private function __construct(public readonly Collection $cards, public readonly Collection $availability,
        private readonly Collection $targets) {}

    public static function load(int $userId, array $scope = []): self
    {
        $targets = ClozePilotTarget::query()->where('user_id', $userId)->get()->keyBy('id');
        if ($targets->isEmpty()) {
            return new self(collect(), collect(), $targets);
        }
        $query = Card::query()->ownedByActiveDeck($userId)->whereIn('cards.cloze_pilot_target_id', $targets->keys())
            ->when($scope['deckId'] ?? null, fn ($query, $id) => $query->where('cards.deck_id', $id))
            ->when($scope['courseId'] ?? null, fn ($query, $id) => $query->where('decks.course_id', $id));
        $cards = ClozeSourceAvailability::select($query)->get()->keyBy('id');
        $history = ClozePilotAvailabilitySnapshot::load($targets->keys()->all());
        $availability = $cards->map(fn (Card $card) => ClozePilotEligibility::availableAt($card, $targets[$card->cloze_pilot_target_id], $history));

        return new self($cards, $availability, $targets);
    }

    /** One sibling per family; future eligibility is evaluated against the caller's reserve horizon. */
    public function ready(Carbon $through, array $statuses = [], ?callable $accept = null): Collection
    {
        return $this->eligible($through, $statuses)->filter($accept ?? fn () => true)->unique('cloze_pilot_target_id')->values();
    }

    public function eligible(Carbon $through, array $statuses = []): Collection
    {
        return $this->cards->filter(function (Card $card) use ($through, $statuses): bool {
            $available = $this->availability->get($card->id);

            return $available !== null && $available->lte($through)
                && ($statuses === [] || in_array($card->study_status->value, $statuses, true));
        })->sortBy(fn (Card $card) => $this->order($card))->values();
    }

    public function delayed(Carbon $at): Collection
    {
        return $this->cards->filter(fn (Card $card) => $this->availability->get($card->id)?->gt($at) ?? false)->values();
    }

    public function blocked(): Collection
    {
        return $this->cards->filter(fn (Card $card) => $this->availability->get($card->id) === null)->values();
    }

    private function order(Card $card): string
    {
        $target = $this->targets[$card->cloze_pilot_target_id];

        return implode(':', [$card->due_at?->format('YmdHisv') ?? '00000000000000000',
            $card->id === $target->production_card_id ? '0' : '1', $card->id]);
    }
}
