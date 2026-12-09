<?php

namespace App\Http\Controllers\Api\Study;

use App\Domain\Study\Actions\GetStudyOverviewAction;
use App\Domain\Study\Actions\StudyCardFilters;
use App\Domain\Study\ClozeQueue\ClozeStudyQueues;
use App\Http\Controllers\Controller;
use App\Http\Requests\Study\ShowStudyOverviewRequest;
use App\Http\Resources\Study\StudyOverviewCompatibilityResource;
use App\Http\Support\AuthenticatedUser;
use App\Http\Support\ClozeQueueRequest;
use Illuminate\Http\JsonResponse;

class ShowStudyOverviewController extends Controller
{
    public function __invoke(
        ShowStudyOverviewRequest $request,
        GetStudyOverviewAction $getStudyOverview,
        ClozeStudyQueues $cloze,
    ): JsonResponse {
        if (ClozeQueueRequest::supported($request)) {
            return StudyOverviewCompatibilityResource::make($cloze->overview(AuthenticatedUser::id($request), ClozeQueueRequest::scope($request)))->response();
        }

        return StudyOverviewCompatibilityResource::make(
            $getStudyOverview->handle(
                userId: AuthenticatedUser::id($request),
                timeZone: $request->timeZone(),
                filters: new StudyCardFilters($request->deckId(), $request->courseId()),
            ),
        )->response()->setStatusCode(200);
    }
}
