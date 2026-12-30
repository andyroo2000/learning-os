<?php

namespace App\Domain\Auth\Actions;

use App\Domain\Auth\Models\ConvoLabOAuthIdentity;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

final class SetUserPasswordAction
{
    public function handle(User $user, string $password, ?string $rememberToken = null): void
    {
        $passwordHash = Hash::make($password);
        $attributes = ['password' => $passwordHash];
        $compatibilityHash = $user->getAttribute('convolab_password_hash');

        $hasWebPassword = is_string($compatibilityHash) && $compatibilityHash !== '';
        if ($hasWebPassword || $this->hasClaimedGoogleAccount($user)) {
            $attributes['convolab_password_hash'] = $passwordHash;
        }

        if ($rememberToken !== null) {
            $attributes['remember_token'] = $rememberToken;
        }

        $user->forceFill($attributes)->save();
    }

    private function hasClaimedGoogleAccount(User $user): bool
    {
        return $user->email_verified_at !== null
            && $user->getAttribute('convolab_id') !== null
            && ConvoLabOAuthIdentity::where('user_id', $user->getKey())
                ->where('provider', ConvoLabOAuthIdentity::GOOGLE_PROVIDER)
                ->whereNotNull('access_granted_at')->exists();
    }
}
