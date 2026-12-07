<?php

namespace App\Http\Controllers\Api\Study;

use App\Domain\Study\ClozePilot\BeginClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotAccess;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozePilot\ClozePilotView;
use App\Domain\Study\ClozePilot\CompleteClozePilotAttempt;
use App\Http\Controllers\Controller;
use App\Http\Requests\Study\ClozePilotAttemptRequest;
use App\Http\Requests\Study\ClozePilotBeginRequest;
use App\Http\Support\AuthenticatedUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClozePilotController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $targets = ClozePilotTarget::query()->where('user_id', AuthenticatedUser::id($request))->orderBy('id')->get();

        return response()->json(['targets' => ClozePilotView::targets($targets, AuthenticatedUser::id($request))]);
    }

    public function begin(ClozePilotBeginRequest $request, string $targetId): JsonResponse
    {
        return app(ClozePilotAccess::class)->locked(AuthenticatedUser::id($request), $targetId, function (ClozePilotTarget $target) use ($request): JsonResponse {
            $attempt = app(BeginClozePilotAttempt::class)->handle($target, $request->cardId(), $request->lesson(), $request->validated('scope', []));

            return response()->json(['attempt' => ClozePilotView::attempt($attempt), 'target' => ClozePilotView::target($target)]);
        });
    }

    public function update(ClozePilotAttemptRequest $request, string $targetId, string $attemptId): JsonResponse
    {
        return app(ClozePilotAccess::class)->locked(AuthenticatedUser::id($request), $targetId, function (ClozePilotTarget $target) use ($request, $attemptId): JsonResponse {
            $attempt = app(CompleteClozePilotAttempt::class)->handle($target, $attemptId, $request->validated('action'));

            return response()->json(['attempt' => ClozePilotView::attempt($attempt), 'target' => ClozePilotView::target($target)]);
        });
    }
}
