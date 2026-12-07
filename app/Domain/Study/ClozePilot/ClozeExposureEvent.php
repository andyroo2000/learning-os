<?php

namespace App\Domain\Study\ClozePilot;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final class ClozeExposureEvent
{
    public static function append(ClozePilotAttempt $attempt, string $kind): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Exposure writes require the owner transaction.');
        }
        $attempt->id ??= strtolower((string) Str::ulid());
        DB::table('cloze_exposure_events')->insert([
            'id' => strtolower((string) Str::ulid()), 'target_id' => $attempt->target_id,
            'card_id' => $attempt->card_id, 'attempt_id' => $attempt->id,
            'context_id' => $attempt->context_id, 'context_revision' => $attempt->context_revision,
            'kind' => $kind, 'occurred_at' => $attempt->exposed_at->format('Y-m-d H:i:s.v'),
            'separation_until' => $attempt->separation_until->format('Y-m-d H:i:s.v'),
            'study_time_zone' => $attempt->study_time_zone, 'practice' => $attempt->practice || $attempt->primed,
            'created_at' => $attempt->exposed_at->format('Y-m-d H:i:s.v'),
        ]);
    }
}
