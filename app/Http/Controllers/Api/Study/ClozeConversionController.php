<?php

namespace App\Http\Controllers\Api\Study;

use App\Domain\Study\ClozeConversion\ApplyClozeConversion;
use App\Domain\Study\ClozeConversion\ClozeConversionAccess;
use App\Domain\Study\ClozeConversion\ClozeConversionPlan;
use App\Domain\Study\ClozeConversion\ClozeConversionView;
use App\Domain\Study\ClozeConversion\PreviewClozeConversion;
use App\Domain\Study\ClozePilot\BeginClozeActivity;
use App\Domain\Study\ClozePilot\ClozePilotView;
use App\Http\Controllers\Controller;
use App\Http\Requests\Study\ClozeConversionApplyRequest;
use App\Http\Requests\Study\ClozeConversionRequest;
use App\Http\Support\AuthenticatedUser;
use Illuminate\Http\JsonResponse;

class ClozeConversionController extends Controller
{
    public function preview(ClozeConversionRequest $request, string $planId): JsonResponse
    {
        $userId = AuthenticatedUser::id($request);

        return app(ClozeConversionAccess::class)->locked($userId, $planId, function (string $id) use ($userId, $request): JsonResponse {
            $plan = app(PreviewClozeConversion::class)->handle($userId, $id, $request->validated('definition'));

            return response()->json(['plan' => ClozeConversionView::plan($plan)]);
        });
    }

    public function apply(ClozeConversionApplyRequest $request, string $planId): JsonResponse
    {
        $userId = AuthenticatedUser::id($request);

        return app(ClozeConversionAccess::class)->locked($userId, $planId, function (string $id) use ($userId, $request): JsonResponse {
            $plan = ClozeConversionPlan::query()->where('user_id', $userId)->findOrFail($id);
            $target = app(ApplyClozeConversion::class)->handle($plan);
            if ($request->validated('previewId') !== null) {
                app(BeginClozeActivity::class)->handle($target, $request->validated('previewId'),
                    ['kind' => 'preview', 'occurredAt' => $request->validated('previewedAt')]);
            }

            return response()->json(['plan' => ClozeConversionView::plan($plan), 'target' => ClozePilotView::target($target)]);
        });
    }
}
