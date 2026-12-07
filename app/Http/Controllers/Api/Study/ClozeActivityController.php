<?php

namespace App\Http\Controllers\Api\Study;

use App\Domain\Study\ClozePilot\BeginClozeActivity;
use App\Domain\Study\ClozePilot\ClozePilotAccess;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozePilot\ClozePilotView;
use App\Http\Controllers\Controller;
use App\Http\Requests\Study\ClozeActivityRequest;
use App\Http\Support\AuthenticatedUser;
use Illuminate\Http\JsonResponse;

class ClozeActivityController extends Controller
{
    public function store(ClozeActivityRequest $request, string $targetId, string $activityId): JsonResponse
    {
        return app(ClozePilotAccess::class)->locked(AuthenticatedUser::id($request), $targetId, function (ClozePilotTarget $target) use ($request, $activityId): JsonResponse {
            $attempt = app(BeginClozeActivity::class)->handle($target, $activityId, $request->validated());

            return response()->json(['activityId' => $attempt->id, 'attempt' => $request->validated('kind') === 'practice' ? ClozePilotView::attempt($attempt) : null, 'target' => ClozePilotView::target($target)]);
        });
    }
}
