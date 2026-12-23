<?php

namespace App\Domain\Study\ClozeOffline;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Reviews\Support\CardReviewStateSnapshot;
use App\Domain\Study\ClozePilot\ClozePilotAvailabilitySnapshot;
use App\Domain\Study\ClozePilot\ClozePilotCards;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ClozePilotEligibility;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozePilot\ClozePilotView;
use App\Domain\Study\ClozePilot\ClozeVoiceSelection;
use App\Http\Resources\Study\StudyCardSummaryResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class ClozeOfflineSnapshot
{
    public static function make(ClozePilotTarget $target): array
    {
        $cards = ClozePilotCards::forTarget($target, true);
        $availability = ClozePilotAvailabilitySnapshot::load([$target->id]);
        $contexts = ClozePilotContext::query()->where('target_id', $target->id)->whereNull('disabled_at')->orderBy('id')->get();
        $answers = ClozeVoiceSelection::answers($target, $contexts);

        return ['version' => 1, 'target' => ClozePilotView::target($target, $availability, $cards),
            'productionCardId' => $target->production_card_id,
            'policyProjection' => ['version' => 1, 'productionActive' => $availability->productionActive($target->id),
                'activatedAt' => $target->production_activated_at?->toJSON()],
            'rotation' => ['cycle' => $target->cycle, 'remainingContextIds' => $target->remaining_context_ids, 'lastContextId' => $target->last_context_id],
            'cards' => $cards->map(fn (Card $card): array => [
                'id' => $card->id, 'card' => StudyCardSummaryResource::make($card)->resolve(),
                'schedule' => CardReviewStateSnapshot::beforeReview($card), 'contentRevision' => $card->content_revision,
                'availableWithoutPolicyAt' => ClozePilotEligibility::withoutLearningPolicy($card, $target, $availability)?->toJSON(),
            ])->values()->all(),
            'contexts' => $contexts->map(fn (ClozePilotContext $context): array => [
                'id' => $context->id, 'revision' => $context->revision, 'evidenceVersion' => $context->evidence_version,
                'bundle' => [...$context->bundle, 'answer' => $answers[$context->id]],
            ])->all(),
            'exposures' => self::latestExposures($target),
        ];
    }

    private static function latestExposures(ClozePilotTarget $target): array
    {
        return DB::table('cloze_exposure_events as e')->leftJoin('cloze_pilot_attempts as a', 'a.id', '=', 'e.attempt_id')
            ->where('e.target_id', $target->id)->select('e.card_id')
            ->selectRaw('MAX(e.occurred_at) AS latest_exposure, MAX(e.separation_until) AS separation_until')
            ->selectRaw("MAX(CASE WHEN e.kind IN ('preview', 'audio') OR e.practice OR a.practice OR a.status = 'preview' THEN e.separation_until END) AS preview_separation")
            ->groupBy('e.card_id')->orderBy('e.card_id')->get()->map(fn ($row): array => [
                'cardId' => $row->card_id, 'exposedAt' => Carbon::parse($row->latest_exposure, 'UTC')->toJSON(),
                'separationUntil' => self::timestamp($row->separation_until),
                'previewSeparationUntil' => self::timestamp($row->preview_separation),
            ])->all();
    }

    private static function timestamp(?string $value): ?string
    {
        return $value === null ? null : Carbon::parse($value, 'UTC')->toJSON();
    }
}
