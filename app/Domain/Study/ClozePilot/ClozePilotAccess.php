<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Support\NewCardQueuePosition;
use App\Support\Identifiers\CanonicalUlid;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ClozePilotAccess
{
    public function locked(int $userId, string $targetId, Closure $operation): mixed
    {
        abort_unless(config('cloze-pilot.enabled'), 404);
        abort_unless(Str::isUlid(trim($targetId)), 404);

        return DB::transaction(function () use ($userId, $targetId, $operation): mixed {
            app(NewCardQueuePosition::class)->lockOwner($userId);
            $target = ClozePilotTarget::query()->where('user_id', $userId)
                ->whereKey(CanonicalUlid::normalize($targetId))->firstOrFail();

            return $operation($target);
        });
    }
}
