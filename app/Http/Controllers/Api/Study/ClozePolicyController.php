<?php

namespace App\Http\Controllers\Api\Study;

use App\Domain\Study\ClozePilot\ClozePilotAccess;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozePilot\ClozePilotView;
use App\Domain\Study\ClozePilot\UpdateClozePolicy;
use App\Http\Controllers\Controller;
use App\Http\Requests\Study\ClozePolicyRequest;
use App\Http\Support\AuthenticatedUser;
use Illuminate\Http\JsonResponse;

class ClozePolicyController extends Controller
{
    public function update(ClozePolicyRequest $request, string $targetId): JsonResponse
    {
        return app(ClozePilotAccess::class)->locked(AuthenticatedUser::id($request), $targetId, function (ClozePilotTarget $target) use ($request): JsonResponse {
            app(UpdateClozePolicy::class)->handle($target, $request->validated());

            return response()->json(['target' => ClozePilotView::target($target)]);
        });
    }
}
