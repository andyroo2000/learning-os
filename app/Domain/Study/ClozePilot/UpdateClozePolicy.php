<?php

namespace App\Domain\Study\ClozePilot;

use Illuminate\Validation\ValidationException;

final class UpdateClozePolicy
{
    public function handle(ClozePilotTarget $target, array $data): void
    {
        $settings = $this->settings($target, $data['settings']);
        $merged = [...ClozePolicySettings::forTarget($target), ...$settings];
        if ($target->policy_version > (int) $data['expectedVersion'] && $merged === ClozePolicySettings::forTarget($target)) {
            return;
        }
        if ($target->policy_version !== (int) $data['expectedVersion']) {
            throw new ClozePilotConflict('policy_changed', 'The learning settings changed. Reload before saving.');
        }
        if (isset($settings['roles']) || isset($settings['keepCardIds'])) {
            $this->validateMembers($target, $settings);
        }
        $target->policy_settings = [...ClozePolicySettings::forTarget($target), ...$settings];
        $target->policy_version++;
        $target->saveOrFail();
        app(RefreshClozePolicy::class)->handle($target);
    }

    private function settings(ClozePilotTarget $target, array $input): array
    {
        $settings = ClozePolicySettings::normalize($input);
        if (array_key_exists('keepCardIds', $settings)) {
            ClozeCardPracticeOverrides::validate($settings['keepCardIds']);
        }
        if (isset($settings['roles'])) {
            $settings['roles'] = ClozePolicyRoles::preserveDuplicates($target, $settings['roles']);
        }

        return $settings;
    }

    private function validateMembers(ClozePilotTarget $target, array $settings): void
    {
        $ids = ClozePilotCards::forTarget($target)->pluck('id')->all();
        $fields = ['roles' => array_keys($settings['roles'] ?? []), 'keepCardIds' => $settings['keepCardIds'] ?? []];
        foreach ($fields as $field => $requested) {
            if (in_array($target->production_card_id, $requested, true) || array_diff($requested, $ids) !== []) {
                throw ValidationException::withMessages(['settings.'.$field => 'Choose sibling cards belonging to this word.']);
            }
        }
    }
}
