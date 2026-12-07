<?php

namespace App\Domain\Study\ClozeConversion;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Flashcards\Sync\CardSyncPayload;
use App\Domain\Study\ClozePilot\ClozeContextEditor;
use App\Domain\Study\ClozePilot\ClozePilotConflict;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozePilot\ClozeWordIdentity;
use App\Domain\Study\ClozePilot\RefreshClozePolicy;
use App\Domain\Sync\Actions\RecordSyncFeedEntryAction;
use App\Domain\Sync\Data\RecordSyncFeedEntryData;

final class ApplyClozeConversion
{
    public function handle(ClozeConversionPlan $plan): ClozePilotTarget
    {
        if ($plan->applied_at !== null) {
            $target = ClozePilotTarget::query()->where('user_id', $plan->user_id)->find($plan->target_id);
            if ($target === null) {
                throw new ClozePilotConflict('conversion_target_deleted', 'The converted word was deleted. This preview cannot be applied again.');
            }

            return $target;
        }
        $data = $plan->input;
        $cards = ClozeConversionCards::load($plan->user_id, $data);
        if (ClozeConversionCards::snapshot($cards) !== $plan->before_cards) {
            throw new ClozePilotConflict('conversion_stale', 'A selected card changed. Create a new conversion preview.');
        }
        app(PreviewClozeConversion::class)->assertUnused($data);
        ClozeWordIdentity::assertAvailable($plan->user_id, $data);
        $target = $this->createTarget($plan, $cards->get($data['productionCardId']));
        $editor = app(ClozeContextEditor::class);
        foreach ($data['contexts'] as $definition) {
            $context = $editor->find($target, $definition['id'], 0, true);
            $editor->save($context, $definition['content']);
            ClozeConversionSources::retain($context, $definition);
            $editor->publish($target, $context);
        }
        foreach ($cards as $card) {
            $this->enroll($card, $target);
        }
        app(RefreshClozePolicy::class)->handle($target);
        $plan->target_id = $target->id;
        $plan->applied_at = now();
        $plan->saveOrFail();

        return $target;
    }

    private function createTarget(ClozeConversionPlan $plan, Card $anchor): ClozePilotTarget
    {
        $data = $plan->input;
        $target = new ClozePilotTarget;
        $target->forceFill(['id' => $data['targetId'], 'user_id' => $plan->user_id,
            'production_card_id' => $anchor->id, 'label' => $data['label'], 'sense' => $data['sense'],
            'word_reading' => $data['reading'], 'time_zone' => $data['timeZone'], 'definition_hash' => $plan->input_hash,
            'production_activated_at' => $anchor->introduced_at === null ? null : now(),
            'policy_settings' => ['roles' => [...$data['roles'], ...array_fill_keys($data['retireProductionCardIds'], 'duplicate_production')]],
        ]);
        $target->saveOrFail();

        return $target;
    }

    private function enroll(Card $card, ClozePilotTarget $target): void
    {
        // Preserve all learning state and book/cohort membership. The saved plan retains
        // original path metadata; the new target now owns eligibility for every selected stage.
        $card->forceFill(['cloze_pilot_target_id' => $target->id, 'variant_group_id' => null,
            'variant_status' => null, 'variant_unlocked_at' => null, 'variant_retired_at' => null]);
        $card->saveOrFail();
        app(RecordSyncFeedEntryAction::class)->handle(RecordSyncFeedEntryData::fromInput(
            userId: $target->user_id, domain: CardSyncPayload::DOMAIN, resourceType: CardSyncPayload::RESOURCE_TYPE,
            resourceId: $card->id, operation: 'update', payload: CardSyncPayload::fromCard($card),
        ));
    }
}
