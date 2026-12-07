<?php

namespace App\Domain\Study\ClozeIntroduction;

use App\Domain\Study\ClozeOffline\ClozeOfflineLease;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use Illuminate\Database\Eloquent\Model;

class ClozeIntroductionReservation extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['reserved_at' => 'datetime'];
    }

    public static function allows(ClozeOfflineLease $lease, ClozePilotAttempt $attempt): bool
    {
        // Match timestamp(3) precision; a whole-second binding can reject an equal instant.
        return self::query()->where('lease_id', $lease->id)->where('card_id', $attempt->card_id)
            ->where('reserved_at', '<=', $attempt->shown_at->copy()->utc()->format('Y-m-d H:i:s.v'))->exists();
    }
}
