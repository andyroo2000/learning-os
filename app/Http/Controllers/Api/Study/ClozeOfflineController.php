<?php

namespace App\Http\Controllers\Api\Study;

use App\Domain\Study\ClozeOffline\ClozeOfflineLease;
use App\Domain\Study\ClozeOffline\CreateClozeOfflineLease;
use App\Domain\Study\ClozeOffline\SyncClozeOfflineEvent;
use App\Domain\Study\ClozePilot\ClozePilotAccess;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Http\Controllers\Controller;
use App\Http\Support\AuthenticatedUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ClozeOfflineController extends Controller
{
    public function sync(Request $request, string $targetId, string $leaseId): JsonResponse
    {
        abort_unless(Str::isUlid(trim($leaseId)), 404);

        return app(ClozePilotAccess::class)->locked(AuthenticatedUser::id($request), $targetId, function (ClozePilotTarget $target) use ($leaseId, $request): JsonResponse {
            $lease = ClozeOfflineLease::query()->where('target_id', $target->id)->where('user_id', $target->user_id)->findOrFail(strtolower(trim($leaseId)));

            return response()->json(['outcome' => app(SyncClozeOfflineEvent::class)->handle($lease, $target, $request->all())]);
        });
    }

    public function prepare(Request $request, string $targetId, string $leaseId): JsonResponse
    {
        return app(ClozePilotAccess::class)->locked(AuthenticatedUser::id($request), $targetId, function (ClozePilotTarget $target) use ($leaseId): JsonResponse {
            $lease = app(CreateClozeOfflineLease::class)->handle($target, $leaseId);

            return response()->json(['lease' => ['id' => $lease->id, 'issuedAt' => $lease->issued_at->toJSON(),
                'expiresAt' => $lease->expires_at->toJSON(), 'snapshot' => $lease->snapshot]]);
        });
    }
}
