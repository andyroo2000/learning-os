<?php

namespace App\Http\Controllers\Api\Study;

use App\Domain\Study\Actions\StartStudySessionAction;
use App\Domain\Study\Actions\StudyCardFilters;
use App\Domain\Study\ClozeQueue\ClozeStudyQueues;
use App\Http\Controllers\Controller;
use App\Http\Requests\Study\StartStudySessionRequest;
use App\Http\Resources\Study\StudySessionResource;
use App\Http\Support\AuthenticatedUser;
use App\Http\Support\ClozeQueueRequest;
use Illuminate\Http\JsonResponse;

class StartStudySessionController extends Controller
{
    public function __invoke(
        StartStudySessionRequest $request,
        StartStudySessionAction $startStudySession,
        ClozeStudyQueues $cloze,
    ): JsonResponse {
        if (ClozeQueueRequest::supported($request)) {
            return StudySessionResource::make($cloze->session(AuthenticatedUser::id($request), ClozeQueueRequest::scope($request)))->response();
        }

        return StudySessionResource::make(
            $startStudySession->handle(
                userId: AuthenticatedUser::id($request),
                timeZone: $request->timeZone(),
                filters: new StudyCardFilters($request->deckId(), $request->courseId()),
            ),
        )->response()->setStatusCode(200);
    }
}
