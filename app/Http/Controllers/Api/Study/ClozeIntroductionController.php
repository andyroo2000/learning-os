<?php

namespace App\Http\Controllers\Api\Study;

use App\Domain\Study\ClozeIntroduction\ReserveClozeIntroduction;
use App\Domain\Study\ClozeOffline\ClozeOfflineLease;
use App\Domain\Study\ClozePilot\ClozePilotAccess;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Http\Controllers\Controller;
use App\Http\Requests\Study\ClozeIntroductionRequest;
use App\Http\Support\AuthenticatedUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class ClozeIntroductionController extends Controller
{
    public function store(ClozeIntroductionRequest $request, string $targetId, string $leaseId, string $reservationId): JsonResponse
    {
        abort_unless(Str::isUlid(trim($leaseId)) && Str::isUlid(trim($reservationId)), 404);

        return app(ClozePilotAccess::class)->locked(AuthenticatedUser::id($request), $targetId, function (ClozePilotTarget $target) use ($request, $leaseId, $reservationId): JsonResponse {
            $lease = ClozeOfflineLease::query()->where('user_id', $target->user_id)->where('target_id', $target->id)
                ->findOrFail(strtolower(trim($leaseId)));
            $reservation = app(ReserveClozeIntroduction::class)->handle($target, $lease,
                ['id' => strtolower(trim($reservationId)), 'cardId' => strtolower($request->validated('cardId')),
                    'scope' => $request->validated('scope', [])]);

            return response()->json(['reservation' => ['id' => $reservation->id, 'cardId' => $reservation->card_id,
                'leaseId' => $lease->id, 'reservedAt' => $reservation->reserved_at->toJSON(), 'expiresAt' => $lease->expires_at->toJSON()]]);
        });
    }
}
