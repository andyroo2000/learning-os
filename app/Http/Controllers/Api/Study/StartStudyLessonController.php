<?php

namespace App\Http\Controllers\Api\Study;

use App\Domain\Study\Actions\StartStudyLessonAction;
use App\Domain\Study\Actions\StudyCardFilters;
use App\Domain\Study\ClozeQueue\ClozeStudyQueues;
use App\Http\Controllers\Controller;
use App\Http\Requests\Study\StartStudyLessonRequest;
use App\Http\Resources\Study\StudySessionResource;
use App\Http\Support\AuthenticatedUser;
use App\Http\Support\ClozeQueueRequest;
use Illuminate\Http\JsonResponse;

class StartStudyLessonController extends Controller
{
    public function __invoke(
        StartStudyLessonRequest $request,
        StartStudyLessonAction $startStudyLesson,
        ClozeStudyQueues $cloze,
    ): JsonResponse {
        if (ClozeQueueRequest::supported($request)) {
            return StudySessionResource::make($cloze->session(AuthenticatedUser::id($request), ClozeQueueRequest::scope($request), true))->response();
        }

        $scope = [
            'timeZone' => $request->timeZone(),
            'deckId' => $request->deckId(),
            'courseId' => $request->courseId(),
        ];
        $userId = AuthenticatedUser::id($request);
        $pileId = $request->validated('pileId');
        $result = $pileId === null
            ? $startStudyLesson->handle($userId, $scope['timeZone'], filters: new StudyCardFilters($scope['deckId'], $scope['courseId']))
            : $startStudyLesson->fromPile($userId, $pileId, $scope);

        return StudySessionResource::make($result)->response()->setStatusCode(200);
    }
}
