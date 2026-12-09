<?php

namespace App\Domain\Flashcards\Support;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Models\Card;
use App\Support\DateTime\StrictIsoDateTime;
use Illuminate\Support\Carbon;

final class CardSchedulerState
{
    private const DEFAULT_STABILITY = 0.1;

    private const DEFAULT_DIFFICULTY = 5;

    private const STATE_NEW = 0;

    private const STATE_LEARNING = 1;

    private const STATE_REVIEW = 2;

    private const STATE_RELEARNING = 3;

    private function __construct() {}

    /**
     * @return array<string, int|float|string|null>
     */
    public static function freshNew(?Carbon $now = null): array
    {
        return self::fresh(
            studyStatus: CardStudyStatus::New,
            dueAt: $now ?? now(),
            now: $now,
        );
    }

    /**
     * @return array<string, int|float|string|null>
     */
    public static function fresh(
        CardStudyStatus $studyStatus,
        ?Carbon $dueAt = null,
        ?Carbon $now = null,
    ): array {
        $now ??= now();
        $dueAt ??= $now;

        return [
            'due' => $dueAt->toJSON(),
            'stability' => self::DEFAULT_STABILITY,
            'difficulty' => self::DEFAULT_DIFFICULTY,
            'elapsed_days' => 0,
            'scheduled_days' => self::scheduledDays($dueAt, $now),
            'learning_steps' => 0,
            'reps' => 0,
            'lapses' => 0,
            'state' => self::stateForStudyStatus($studyStatus),
            'last_review' => null,
        ];
    }

    /**
     * @return array<string, int|float|string|null>
     */
    public static function dueOverride(
        Card $card,
        CardStudyStatus $studyStatus,
        Carbon $dueAt,
        Carbon $now,
    ): array {
        $existing = self::existing($card);
        $existingDue = self::due($existing);
        $dueIsUnchanged = $existingDue !== null && $existingDue->equalTo($dueAt);

        $state = self::fresh($studyStatus, $dueAt, $now);
        foreach (['stability', 'difficulty'] as $key) {
            $state[$key] = self::numeric($existing, $key, $state[$key]);
        }
        foreach (['elapsed_days', 'learning_steps', 'reps', 'lapses'] as $key) {
            $state[$key] = self::integer($existing, $key, 0);
        }
        if ($dueIsUnchanged) {
            $state['scheduled_days'] = self::integer($existing, 'scheduled_days', $state['scheduled_days']);
        }
        $state['last_review'] = self::lastReview($existing)?->toJSON();

        return $state + array_intersect_key($existing ?? [], ['mastery_hold' => true]);
    }

    /**
     * @return array<string, int|float|string|null>
     */
    public static function forStudyStatus(
        CardStudyStatus $studyStatus,
        ?Carbon $dueAt = null,
        ?Carbon $now = null,
    ): array {
        return self::fresh($studyStatus, $dueAt, $now);
    }

    public static function studyStatus(Card $card, ?CardStudyStatus $fallback = null): CardStudyStatus
    {
        $state = self::integer(self::existing($card), 'state', -1);

        return match ($state) {
            self::STATE_NEW => CardStudyStatus::New,
            self::STATE_LEARNING => CardStudyStatus::Learning,
            self::STATE_REVIEW => CardStudyStatus::Review,
            self::STATE_RELEARNING => CardStudyStatus::Relearning,
            default => $fallback ?? ($card->study_status ?? CardStudyStatus::New),
        };
    }

    private static function stateForStudyStatus(CardStudyStatus $studyStatus): int
    {
        return match ($studyStatus) {
            CardStudyStatus::New => self::STATE_NEW,
            CardStudyStatus::Learning => self::STATE_LEARNING,
            CardStudyStatus::Review,
            CardStudyStatus::Suspended,
            CardStudyStatus::Buried => self::STATE_REVIEW,
            CardStudyStatus::Relearning => self::STATE_RELEARNING,
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function existing(Card $card): ?array
    {
        return is_array($card->scheduler_state) ? $card->scheduler_state : null;
    }

    /**
     * @param  array<string, mixed>|null  $state
     */
    private static function numeric(?array $state, string $key, int|float $default): int|float
    {
        $value = $state[$key] ?? null;

        return is_int($value) || is_float($value) ? $value : $default;
    }

    /**
     * @param  array<string, mixed>|null  $state
     */
    private static function integer(?array $state, string $key, int $default): int
    {
        $value = $state[$key] ?? null;

        return is_int($value) ? $value : $default;
    }

    /**
     * @param  array<string, mixed>|null  $state
     */
    private static function lastReview(?array $state): ?Carbon
    {
        $value = $state['last_review'] ?? null;

        return self::parseNullableDate($value);
    }

    /**
     * @param  array<string, mixed>|null  $state
     */
    private static function due(?array $state): ?Carbon
    {
        $value = $state['due'] ?? null;

        return self::parseNullableDate($value);
    }

    private static function parseNullableDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return StrictIsoDateTime::parseOrNull(trim($value));
    }

    private static function scheduledDays(Carbon $dueAt, Carbon $from): int
    {
        $days = (int) round(($dueAt->getTimestamp() - $from->getTimestamp()) / 86400);

        return max(0, $days);
    }
}
