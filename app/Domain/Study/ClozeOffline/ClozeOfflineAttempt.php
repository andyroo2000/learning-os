<?php

namespace App\Domain\Study\ClozeOffline;

use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotConflict;
use Illuminate\Support\Carbon;

final class ClozeOfflineAttempt
{
    public static function prepare(ClozeOfflineLease $lease, array $input): ClozePilotAttempt
    {
        $snapshot = $lease->snapshot;
        $card = collect($snapshot['cards'])->firstWhere('id', $input['cardId']);
        abort_if($card === null, 404);
        $context = self::context($snapshot, $input);
        $attempt = ClozePilotAttempt::query()->find($input['attemptId']);
        if ($attempt !== null) {
            self::assertContinuation($attempt, $lease, $input);

            return $attempt;
        }
        $display = $card['card'];
        if ($context !== null) {
            $display['prompt'] = $context['bundle']['prompt'];
            $display['answer'] = $context['bundle']['answer'];
            unset($display['presentation']);
        }
        $attempt = new ClozePilotAttempt;
        $attempt->forceFill(['id' => $input['attemptId'], 'target_id' => $lease->target_id, 'card_id' => $input['cardId'],
            'offline_lease_id' => $lease->id, 'context_id' => $context['id'] ?? null,
            'context_revision' => $context['revision'] ?? null, 'evidence_version' => $context['evidenceVersion'] ?? null,
            'card_snapshot' => $display, 'state_fingerprint' => hash('sha256', json_encode($card['schedule'], JSON_THROW_ON_ERROR)),
            'shown_at' => Carbon::parse($input['shownAt']), 'study_time_zone' => $input['timeZone'],
            'practice' => $input['kind'] === 'practice', 'initial_learning' => $input['kind'] === 'lesson', 'status' => 'started']);

        return $attempt;
    }

    public static function mergePhases(ClozePilotAttempt $attempt, array $input): array
    {
        foreach (['revealedAt', 'reviewedAt', 'rating'] as $field) {
            $input[$field] ??= $attempt->offline_input[$field] ?? null;
        }

        return $input;
    }

    private static function context(array $snapshot, array $input): ?array
    {
        if ($input['contextId'] === null) {
            if ($input['cardId'] === $snapshot['productionCardId'] && in_array($input['kind'], ['review', 'lesson', 'practice'], true)) {
                throw new ClozePilotConflict('offline_context_required', 'Choose a prepared context for production.');
            }

            return null;
        }
        abort_unless($input['cardId'] === $snapshot['productionCardId'], 404);
        $context = collect($snapshot['contexts'])->firstWhere('id', $input['contextId']);
        abort_unless($context !== null && $context['revision'] === $input['contextRevision'], 404);

        return $context;
    }

    private static function assertContinuation(ClozePilotAttempt $attempt, ClozeOfflineLease $lease, array $input): void
    {
        abort_unless($attempt->target_id === $lease->target_id, 404);
        $previous = $attempt->offline_input;
        if ($attempt->offline_lease_id !== $lease->id || $previous === null) {
            throw new ClozePilotConflict('offline_attempt_used', 'This attempt identity already belongs to another session.');
        }
        $fixed = ['attemptId', 'cardId', 'contextId', 'contextRevision', 'shownAt', 'timeZone', 'kind'];
        $frozen = array_intersect_key($previous, array_flip($fixed));
        $acknowledged = array_filter(array_intersect_key($previous, array_flip(['revealedAt', 'reviewedAt', 'rating'])),
            fn ($value): bool => $value !== null);
        $supplied = array_filter($acknowledged, fn ($value, string $field): bool => $input[$field] !== null, ARRAY_FILTER_USE_BOTH);
        foreach ([...$frozen, ...$supplied] as $field => $value) {
            if ($value !== $input[$field]) {
                throw new ClozePilotConflict('offline_attempt_changed', 'A frozen prompt or acknowledged reveal or grade cannot change.');
            }
        }
    }
}
