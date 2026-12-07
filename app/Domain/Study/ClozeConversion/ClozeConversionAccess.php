<?php

namespace App\Domain\Study\ClozeConversion;

use App\Domain\Flashcards\Support\NewCardQueuePosition;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ClozeConversionAccess
{
    public function locked(int $userId, string $id, Closure $operation): mixed
    {
        abort_unless(Str::isUlid(trim($id)), 404);

        return DB::transaction(function () use ($userId, $id, $operation): mixed {
            app(NewCardQueuePosition::class)->lockOwner($userId);

            return $operation(strtolower(trim($id)));
        });
    }
}
