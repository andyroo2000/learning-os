<?php

namespace App\Domain\Study\ClozePilot;

use Illuminate\Validation\ValidationException;

final class ClozePolicyRoles
{
    public static function preserveDuplicates(ClozePilotTarget $target, array $roles): array
    {
        $current = ClozePolicySettings::forTarget($target)['roles'];
        $duplicates = array_filter($current, fn (string $role): bool => $role === 'duplicate_production');
        $requestedDuplicates = array_filter($roles, fn (string $role): bool => $role === 'duplicate_production');
        $changesExisting = array_diff_assoc(array_intersect_key($roles, $duplicates), $duplicates) !== [];
        $addsNew = array_diff_key($requestedDuplicates, $duplicates) !== [];
        if ($changesExisting || $addsNew) {
            throw ValidationException::withMessages(['settings.roles' => 'Duplicate production assignments are managed through card conversion.']);
        }
        $roles = [...$roles, ...$duplicates];
        ksort($roles);

        return $roles;
    }
}
