<?php

namespace App\Domain\Study\ClozeOffline;

use App\Domain\Reviews\Models\CardReviewEvent;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ClozeReconciliationHistory
{
    public function __construct(public readonly Collection $attempts, public readonly Collection $reviews,
        public readonly ClozeExposureHistory $exposures) {}

    public static function load(ClozePilotTarget $target): self
    {
        $attempts = ClozePilotAttempt::query()->where('target_id', $target->id)->orderBy('reviewed_at')->orderBy('id')->get()->keyBy('id');
        $ledger = DB::table('cloze_exposure_events')->where('target_id', $target->id)->get();
        $reviews = CardReviewEvent::query()->whereIn('id', $attempts->keys())->orderBy('reviewed_at')->orderBy('id')->get()->keyBy('id');

        return new self($attempts, $reviews, new ClozeExposureHistory($ledger, $attempts));
    }
}
