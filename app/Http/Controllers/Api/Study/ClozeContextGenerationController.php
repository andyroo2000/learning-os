<?php

namespace App\Http\Controllers\Api\Study;

use App\Domain\Study\ClozePilot\ClozeContextGeneration;
use App\Domain\Study\ClozePilot\ClozeContextView;
use App\Domain\Study\ClozePilot\ClozePilotAccess;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozePilot\RequestClozeContextGeneration;
use App\Http\Controllers\Controller;
use App\Http\Requests\Study\ClozeContextGenerationRequest;
use App\Http\Resources\Study\ClozeContextGenerationResource;
use App\Http\Support\AuthenticatedUser;
use App\Jobs\GenerateClozeContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClozeContextGenerationController extends Controller
{
    public function __construct(private readonly ClozePilotAccess $access, private readonly RequestClozeContextGeneration $generate) {}

    public function store(ClozeContextGenerationRequest $request, string $targetId, string $contextId): JsonResponse
    {
        $generation = $this->access->locked(AuthenticatedUser::id($request), $targetId,
            fn (ClozePilotTarget $target): ClozeContextGeneration => $this->generate->handle($target, $contextId, $request->validated()));
        if ($generation->status === 'queued') {
            GenerateClozeContext::dispatch($generation->id)->afterCommit();
        }

        return response()->json(['generation' => (new ClozeContextGenerationResource($generation))->resolve($request)]);
    }

    public function show(Request $request, string $targetId, string $contextId, string $generationId): JsonResponse
    {
        return $this->access->locked(AuthenticatedUser::id($request), $targetId, function (ClozePilotTarget $target) use ($request, $contextId, $generationId): JsonResponse {
            $generation = ClozeContextGeneration::query()->where('target_id', $target->id)->where('context_id', strtolower($contextId))
                ->whereKey(strtolower($generationId))->firstOrFail();
            $generation->expire();
            $context = ClozePilotContext::query()->findOrFail($generation->context_id);

            return response()->json(['generation' => (new ClozeContextGenerationResource($generation))->resolve($request),
                'context' => ClozeContextView::context($context)]);
        });
    }
}
