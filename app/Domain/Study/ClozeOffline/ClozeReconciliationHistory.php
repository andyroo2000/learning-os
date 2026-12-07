<?php

namespace App\Domain\Study\ClozeOffline;

use App\Domain\Reviews\Models\CardReviewEvent;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ClozeReconciliationHistory
{
    public function __construct(public readonly Collection $attempts, public readonly Collection $reviews,
        public readonly ClozeExposureHistory $exposures) {}

    public static function load(ClozePilotTarget $target, ClozeOfflineLease $lease): self
    {
        $attempts = ClozePilotAttempt::query()->where('target_id', $target->id)
            ->where(fn ($query) => $query->where('reviewed_at', '>=', $lease->issued_at)->orWhere('offline_lease_id', $lease->id))
            ->orderBy('reviewed_at')->orderBy('id')->get()->keyBy('id');
        $earliest = $attempts->pluck('shown_at')->filter()->min() ?? $lease->issued_at;
        // Policy spacing is capped at seven days. The extra day also covers legacy local-day boundaries.
        $cutoff = $lease->issued_at->copy()->min($earliest)->subDays(8);
        $ledger = self::ledger($target, $cutoff);
        $reviews = CardReviewEvent::query()->whereIn('id', $attempts->keys())->orderBy('reviewed_at')->orderBy('id')->get()->keyBy('id');

        return new self($attempts, $reviews, new ClozeExposureHistory($ledger, $attempts));
    }

    private static function ledger(ClozePilotTarget $target, Carbon $cutoff): Collection
    {
        $recent = DB::table('cloze_exposure_events')->where('target_id', $target->id)->where('occurred_at', '>=', $cutoff)->get();
        // Two distinct prior attempts suffice when previous-family lookup excludes the current attempt.
        // Read two indexed rows instead of grouping or hydrating the historical ledger.
        $older = DB::table('cloze_exposure_events')->where('target_id', $target->id)->where('occurred_at', '<', $cutoff)->orderByDesc('occurred_at');
        $first = (clone $older)->first();
        if ($first === null) {
            return $recent;
        }
        $recent->push($first);
        $second = (clone $older)->where('attempt_id', '!=', $first->attempt_id)->first();
        if ($second !== null) {
            $recent->push($second);
        }

        return $recent;
    }
}
