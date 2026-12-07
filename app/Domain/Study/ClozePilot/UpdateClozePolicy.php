<?php

namespace App\Domain\Study\ClozePilot;

use Illuminate\Validation\ValidationException;

final class UpdateClozePolicy
{
    public function handle(ClozePilotTarget $target, array $data): void
    {
        $data['settings'] = ClozePolicySettings::normalize($data['settings']);
        if (isset($data['settings']['roles'])) {
            $data['settings']['roles'] = ClozePolicyRoles::preserveDuplicates($target, $data['settings']['roles']);
        }
        $merged = [...ClozePolicySettings::forTarget($target), ...$data['settings']];
        if ($target->policy_version > (int) $data['expectedVersion'] && $merged === ClozePolicySettings::forTarget($target)) {
            return;
        }
        if ($target->policy_version !== (int) $data['expectedVersion']) {
            throw new ClozePilotConflict('policy_changed', 'The learning settings changed. Reload before saving.');
        }
        $settings = $data['settings'];
        if (isset($settings['roles'])) {
            $this->validateRoles($target, $settings['roles']);
        }
        $target->policy_settings = [...ClozePolicySettings::forTarget($target), ...$settings];
        $target->policy_version++;
        $target->saveOrFail();
        app(RefreshClozePolicy::class)->handle($target);
    }

    private function validateRoles(ClozePilotTarget $target, array $roles): void
    {
        $ids = ClozePilotCards::forTarget($target)->pluck('id')->all();
        foreach (array_keys($roles) as $id) {
            if ($id === $target->production_card_id || ! in_array($id, $ids, true)) {
                throw ValidationException::withMessages(['settings.roles' => 'Choose recognition cards belonging to this word.']);
            }
        }
    }
}
