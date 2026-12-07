<?php

namespace App\Domain\Study\ClozeIntroduction;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\ClozeOffline\ClozeOfflineLease;
use App\Domain\Study\ClozePilot\ClozePilotCards;
use App\Domain\Study\ClozePilot\ClozePilotConflict;
use App\Domain\Study\ClozePilot\ClozePilotEligibility;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozeQueue\ClozeNewCardEligibility;
use App\Domain\Study\Models\StudySettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

final class ReserveClozeIntroduction
{
    // Owner transaction precedes card locks. Reserving is not display or introduction.
    public function handle(ClozePilotTarget $target, ClozeOfflineLease $lease, array $input): ClozeIntroductionReservation
    {
        foreach (['id', 'cardId'] as $key) {
            abort_unless(is_string($input[$key] ?? null) && Str::isUlid(trim($input[$key])), 404);
            $input[$key] = strtolower(trim($input[$key]));
        }
        $existing = ClozeIntroductionReservation::query()->find($input['id']);
        if ($existing !== null) {
            abort_unless($existing->lease_id === $lease->id, 404);
            if ($existing->card_id !== $input['cardId']) {
                throw new ClozePilotConflict('introduction_changed', 'Use the original card for this introduction reservation.');
            }

            return $existing;
        }
        $this->assertAvailable($target, $lease, $input['cardId']);
        if (ClozeIntroductionReservation::query()->where('lease_id', $lease->id)->where('card_id', $input['cardId'])->exists()) {
            throw new ClozePilotConflict('introduction_reserved', 'This prepared card already has an introduction reservation.');
        }
        $reservation = new ClozeIntroductionReservation;
        $reservation->forceFill(['id' => $input['id'], 'lease_id' => $lease->id,
            'card_id' => $input['cardId'], 'reserved_at' => now()])->saveOrFail();

        return $reservation;
    }

    private function assertAvailable(ClozePilotTarget $target, ClozeOfflineLease $lease, string $cardId): void
    {
        $prepared = collect($lease->snapshot['cards'])->firstWhere('id', $cardId);
        $card = ClozePilotCards::forTarget($target, true)->firstWhere('id', $cardId);
        abort_if($card === null || $prepared === null, 404);
        $now = now();
        if ($lease->expires_at->lt($now) || $lease->snapshot['target']['policyVersion'] !== $target->policy_version) {
            throw new ClozePilotConflict('introduction_bundle_stale', 'Prepare a current bundle before introducing this card.');
        }
        if (! $this->newInBothStates($card, $prepared) || ! $this->queueAllows($card, $target, $now)) {
            throw new ClozePilotConflict('introduction_unavailable', 'This card is not available in the new-card queue.');
        }
    }

    private function newInBothStates(Card $card, array $prepared): bool
    {
        return $card->study_status === CardStudyStatus::New && $prepared['schedule']['study_status'] === 'new';
    }

    private function queueAllows(Card $card, ClozePilotTarget $target, Carbon $now): bool
    {
        $available = ClozePilotEligibility::availableAt($card, $target);
        if ($available === null || $available->gt($now)) {
            return false;
        }
        $settings = StudySettings::query()->where('user_id', $target->user_id)->first();

        return ClozeNewCardEligibility::allows($card, $settings, $now);
    }
}
