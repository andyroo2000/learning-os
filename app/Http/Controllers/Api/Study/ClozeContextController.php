<?php

namespace App\Http\Controllers\Api\Study;

use App\Domain\Study\ClozePilot\ClozeContextActions;
use App\Domain\Study\ClozePilot\ClozeContextView;
use App\Domain\Study\ClozePilot\ClozePilotAccess;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozePilot\ClozeVoiceVariant;
use App\Http\Controllers\Controller;
use App\Http\Requests\Study\ClozeContextRequest;
use App\Http\Support\AuthenticatedUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClozeContextController extends Controller
{
    public function index(Request $request, string $targetId): JsonResponse
    {
        return app(ClozePilotAccess::class)->locked(AuthenticatedUser::id($request), $targetId, function (ClozePilotTarget $target): JsonResponse {
            $contexts = ClozePilotContext::query()->where('target_id', $target->id)->orderBy('id')->get();
            $rotating = ClozeVoiceVariant::query()->whereIn('context_id', $contexts->modelKeys())
                ->distinct()->get(['context_id', 'base_audio_id'])->groupBy('context_id');
            $views = $contexts->map(fn (ClozePilotContext $context): array => ClozeContextView::context(
                $context, $rotating->get($context->id)?->contains('base_audio_id', ClozeVoiceVariant::baseAudioId($context)) ?? false,
            ));

            return response()->json(['target' => ['id' => $target->id, 'label' => $target->label, 'sense' => $target->sense],
                'contexts' => $views->all()]);
        });
    }

    public function update(ClozeContextRequest $request, string $targetId, string $contextId): JsonResponse
    {
        return app(ClozePilotAccess::class)->locked(AuthenticatedUser::id($request), $targetId, function (ClozePilotTarget $target) use ($request, $contextId): JsonResponse {
            $context = app(ClozeContextActions::class)->handle($target, $contextId, $request->validated());

            return response()->json(['context' => ClozeContextView::context($context)]);
        });
    }
}
