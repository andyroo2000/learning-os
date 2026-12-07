<?php

namespace App\Http\Controllers\Api\Study;

use App\Domain\Study\ClozePilot\RecordClozePlayback;
use App\Http\Controllers\Controller;
use App\Http\Requests\Study\ClozePlaybackRequest;
use App\Http\Support\AuthenticatedUser;
use Illuminate\Http\JsonResponse;

class ClozePlaybackController extends Controller
{
    public function __construct(private readonly RecordClozePlayback $record) {}

    public function store(ClozePlaybackRequest $request, string $targetId, string $attemptId, string $activityId): JsonResponse
    {
        return response()->json(['outcome' => $this->record->handle(AuthenticatedUser::id($request), $targetId,
            $attemptId, [...$request->validated(), 'id' => $activityId])]);
    }
}
