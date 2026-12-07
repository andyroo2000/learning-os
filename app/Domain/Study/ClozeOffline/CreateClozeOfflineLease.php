<?php

namespace App\Domain\Study\ClozeOffline;

use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozePilot\RefreshClozePolicy;
use Illuminate\Support\Str;

final class CreateClozeOfflineLease
{
    // Called inside ClozePilotAccess's owner transaction. Exporting is not exposure.
    public function handle(ClozePilotTarget $target, string $id): ClozeOfflineLease
    {
        abort_unless(Str::isUlid(trim($id)), 404);
        $id = strtolower(trim($id));
        $existing = ClozeOfflineLease::query()->find($id);
        if ($existing !== null) {
            abort_unless($existing->user_id === $target->user_id && $existing->target_id === $target->id, 404);

            return $existing;
        }
        app(RefreshClozePolicy::class)->handle($target);
        $lease = new ClozeOfflineLease;
        $issued = now();
        $lease->forceFill(['id' => $id, 'user_id' => $target->user_id, 'target_id' => $target->id,
            'issued_at' => $issued, 'expires_at' => $issued->copy()->addDays(5),
            'snapshot' => ClozeOfflineSnapshot::make($target)]);
        $lease->saveOrFail();

        return $lease;
    }
}
