<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Models\Card;
use Illuminate\Support\Str;

final class BeginClozeActivity
{
    public function handle(ClozePilotTarget $target, string $id, array $input): ClozePilotAttempt
    {
        abort_unless(Str::isUlid(trim($id)), 404);
        $id = strtolower(trim($id));
        $input['cardId'] ??= $target->production_card_id;
        $identity = hash('sha256', json_encode([$input['kind'], strtolower($input['cardId']),
            strtolower($input['contextId'] ?? '')], JSON_THROW_ON_ERROR));
        $existing = ClozePilotAttempt::query()->find($id);
        if ($existing !== null) {
            abort_unless($existing->target_id === $target->id, 404);
            if ($existing->activity_identity !== $identity) {
                throw new ClozePilotConflict('activity_changed', 'Use a new identity for a different display or practice attempt.');
            }

            return $existing;
        }
        $card = ClozePilotCards::forTarget($target, true)->firstWhere('id', strtolower($input['cardId']));
        abort_if($card === null, 404);
        $context = $this->context($target, $card, $input);
        $attempt = $this->make($target, $card, $context, ['id' => $id, 'kind' => $input['kind']]);
        $attempt->activity_identity = $identity;
        $attempt->saveOrFail();

        return $attempt;
    }

    private function context(ClozePilotTarget $target, Card $card, array $input): ?ClozePilotContext
    {
        $contextId = $input['contextId'] ?? null;
        if ($input['kind'] !== 'practice' && $contextId === null) {
            return null;
        }
        if ($card->id !== $target->production_card_id) {
            abort_unless($contextId === null, 404);

            return null;
        }
        $query = ClozePilotContext::query()->where('target_id', $target->id)->whereNull('disabled_at');
        if ($contextId !== null) {
            $query->whereKey(strtolower($contextId));
        }

        // Voluntary practice does not consume or reset the scheduled rotation.
        return $query->orderBy('id')->firstOrFail();
    }

    private function make(ClozePilotTarget $target, Card $card, ?ClozePilotContext $context, array $activity): ClozePilotAttempt
    {
        $kind = $activity['kind'];
        if ($kind === 'practice' && $card->study_status === CardStudyStatus::Suspended) {
            throw new ClozePilotConflict('card_suspended', 'Resume this card before practising it.');
        }
        $attempt = new ClozePilotAttempt;
        $attempt->forceFill(['id' => $activity['id'], 'target_id' => $target->id, 'card_id' => $card->id,
            'context_id' => $context?->id, 'context_revision' => $context?->revision, 'evidence_version' => $context?->evidence_version,
            'card_snapshot' => $kind === 'practice' ? ClozeAttemptPresentation::snapshot($card, $context) : [],
            'state_fingerprint' => ClozePilotAttempt::fingerprint($card),
            'status' => $kind === 'practice' ? 'started' : 'preview', 'practice' => $kind === 'practice']);
        ClozeExposure::begin($attempt, $target, $card, $kind);

        return $attempt;
    }
}
