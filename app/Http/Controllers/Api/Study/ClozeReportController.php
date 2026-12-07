<?php

namespace App\Http\Controllers\Api\Study;

use App\Domain\Study\ClozePilot\ReportClozeContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Study\ClozeReportRequest;
use App\Http\Support\AuthenticatedUser;
use Illuminate\Http\JsonResponse;

class ClozeReportController extends Controller
{
    public function __construct(private readonly ReportClozeContext $report) {}

    public function store(ClozeReportRequest $request, string $targetId, string $attemptId, string $activityId): JsonResponse
    {
        return response()->json(['outcome' => $this->report->handle(AuthenticatedUser::id($request), $targetId,
            $attemptId, [...$request->validated(), 'id' => $activityId])]);
    }
}
