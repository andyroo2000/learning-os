<?php

namespace App\Domain\Study\ClozeOffline;

use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class ClozeExposureHistory
{
    public function __construct(private readonly Collection $events, private readonly Collection $attempts) {}

    public function primes(ClozePilotAttempt $attempt): bool
    {
        foreach ($this->events as $event) {
            if ($this->interferes($event, $attempt)) {
                return true;
            }
        }

        return false;
    }

    private function interferes(object $event, ClozePilotAttempt $attempt): bool
    {
        if ($event->attempt_id === $attempt->id || $attempt->shown_at === null) {
            return false;
        }
        $at = Carbon::parse($event->occurred_at, 'UTC');
        if ($at->gt($attempt->reviewed_at ?? now())) {
            return false;
        }
        if ($event->card_id === $attempt->card_id && ! $this->isPreview($event)) {
            return false;
        }

        return $at->gte($attempt->shown_at) || $this->separation($event)->gt($attempt->shown_at);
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
        $latest = null;
        foreach ($this->events as $event) {
            $at = Carbon::parse($event->occurred_at, 'UTC');
            if ($event->attempt_id !== $attempt->id && $at->lte($attempt->shown_at)) {
                $latest = $latest === null ? $at : $latest->max($at);
            }
        }

        return $latest;
    }
}
