<?php

namespace App\Domain\Study\ClozeConversion;

use App\Domain\Study\ClozePilot\ClozeContextBundle;
use App\Domain\Study\ClozePilot\ClozePilotConflict;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozePilot\ClozeWordIdentity;

final class PreviewClozeConversion
{
    public function handle(int $userId, string $id, array $input): ClozeConversionPlan
    {
        $data = ClozeConversionInput::validate($input);
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $existing = ClozeConversionPlan::query()->find($id);
        if ($existing !== null) {
            abort_unless($existing->user_id === $userId, 404);
            if ($existing->input_hash !== $hash) {
                throw new ClozePilotConflict('conversion_changed', 'Use a new preview identity for different conversion choices.');
            }

            return $existing;
        }
        ClozeWordIdentity::assertAvailable($userId, $data);
        $cards = ClozeConversionCards::load($userId, $data);
        ClozeConversionSources::assertCurrent($data, $cards);
        $this->assertUnused($data);
        foreach ($data['contexts'] as $context) {
            ClozeContextBundle::make($userId, $context['content']);
        }
        $plan = new ClozeConversionPlan;
        $plan->id = $id;
        $plan->user_id = $userId;
        $plan->input_hash = $hash;
        $plan->input = $data;
        $plan->before_cards = ClozeConversionCards::snapshot($cards);
        $plan->saveOrFail();

        return $plan;
    }

    public function assertUnused(array $data): void
    {
        if (ClozePilotTarget::query()->whereKey($data['targetId'])->exists()
            || ClozePilotContext::query()->whereIn('id', array_column($data['contexts'], 'id'))->exists()) {
            throw new ClozePilotConflict('conversion_identity_used', 'Choose unused target and context identities.');
        }
    }
}
