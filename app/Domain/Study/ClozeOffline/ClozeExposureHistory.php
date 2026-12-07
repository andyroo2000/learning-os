<?php

namespace App\Domain\Study\ClozeOffline;

use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class ClozeExposureHistory
{
    private array $ordered;

    private int $maximumSeparation = 0;

    public function __construct(Collection $events, private readonly Collection $attempts)
    {
        $this->ordered = $events->map(function (object $event): array {
            $at = Carbon::parse($event->occurred_at, 'UTC')->getTimestampMs();
            $until = $this->separation($event)->getTimestampMs();
            $this->maximumSeparation = max($this->maximumSeparation, $until - $at);

            return ['event' => $event, 'at' => $at, 'until' => $until];
        })->sortBy('at')->values()->all();
    }

    public function primes(ClozePilotAttempt $attempt): bool
    {
        if ($attempt->shown_at === null || $attempt->reviewed_at === null) {
            return false;
        }
        $shown = $attempt->shown_at->getTimestampMs();
        $end = $this->after($attempt->reviewed_at->getTimestampMs());
        $start = $this->after($shown - $this->maximumSeparation - 1);
        for ($index = $start; $index < $end; $index++) {
            $entry = $this->ordered[$index];
            if ($this->interferes($entry, $attempt, $shown)) {
                return true;
            }
        }

        return false;
    }

    private function interferes(array $entry, ClozePilotAttempt $attempt, int $shown): bool
    {
        $event = $entry['event'];
        if ($event->attempt_id === $attempt->id) {
            return false;
        }
        if ($event->card_id === $attempt->card_id && ! $this->isPreview($event)) {
            return false;
        }

        return $entry['at'] >= $shown || $entry['until'] > $shown;
    }

    private function isPreview(object $event): bool
    {
        return in_array($event->kind, ['preview', 'audio'], true) || $event->practice
            || $this->attempts->get($event->attempt_id)?->practice
            || $this->attempts->get($event->attempt_id)?->status === 'preview';
    }

    private function separation(object $event): Carbon
    {
        if ($event->separation_until !== null) {
            return Carbon::parse($event->separation_until, 'UTC');
        }
        $at = Carbon::parse($event->occurred_at, 'UTC');
        $nextDay = $at->copy()->setTimezone($event->study_time_zone)->addDay()->startOfDay()->utc();

        return $at->addHours(24)->max($nextDay);
    }

    public function previous(ClozePilotAttempt $attempt): ?Carbon
    {
        if ($attempt->shown_at === null) {
            return null;
        }
        for ($index = $this->after($attempt->shown_at->getTimestampMs()) - 1; $index >= 0; $index--) {
            $entry = $this->ordered[$index];
            if ($entry['event']->attempt_id !== $attempt->id) {
                return Carbon::createFromTimestampMsUTC($entry['at']);
            }
        }

        return null;
    }

    // Upper bound: the first event strictly after the supplied millisecond.
    private function after(int $time): int
    {
        $low = 0;
        $high = count($this->ordered);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($this->ordered[$middle]['at'] <= $time) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }
}
