<?php

namespace App\Domain\Study\ClozeOffline;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Support\FsrsReviewScheduler;
use App\Domain\Reviews\Enums\CardReviewRating;
use Illuminate\Support\Carbon;

final class ClozeScheduleTransition
{
    public static function review(array $before, string $rating, Carbon $at, bool $cap): array
    {
        $status = CardStudyStatus::from($before['study_status']);
        $schedule = FsrsReviewScheduler::review($before['scheduler_state'], $status, CardReviewRating::from($rating), $at);
        if ($cap && $schedule['dueAt']->gt($at->copy()->addDays(7))) {
            $schedule['dueAt'] = $at->copy()->addDays(7);
            $schedule['schedulerState']['due'] = $schedule['dueAt']->toJSON();
            $schedule['schedulerState']['scheduled_days'] = 7;
        }

        return [...$before, 'study_status' => $schedule['studyStatus']->value, 'new_queue_position' => null,
            'scheduler_state' => $schedule['schedulerState'], 'due_at' => $schedule['dueAt']->toJSON(),
            'introduced_at' => self::introducedAt($before, $at),
            'failed_at' => $rating === 'again' ? $at->toJSON() : null, 'last_reviewed_at' => $at->toJSON()];
    }

    public static function recordedAfter(array $before, array $scheduler, string $rating, Carbon $at): array
    {
        $status = match ($scheduler['state']) {
            1 => 'learning', 2 => 'review', 3 => 'relearning', default => 'new',
        };

        return [...$before, 'study_status' => $status, 'new_queue_position' => null,
            'scheduler_state' => $scheduler, 'due_at' => $scheduler['due'],
            'introduced_at' => self::introducedAt($before, $at),
            'failed_at' => $rating === 'again' ? $at->toJSON() : null, 'last_reviewed_at' => $at->toJSON()];
    }

    public static function manualChanges(array $expected, array $actual): array
    {
        return array_filter($actual, fn ($value, string $key): bool => ! ClozeScheduleValue::same($value, $expected[$key] ?? null), ARRAY_FILTER_USE_BOTH);
    }

    private static function introducedAt(array $before, Carbon $at): ?string
    {
        return $before['study_status'] === 'new' ? ($before['introduced_at'] ?? $at->toJSON()) : $before['introduced_at'];
    }
}
