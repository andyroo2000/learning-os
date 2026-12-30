<?php

namespace Tests\Feature\Auth;

use App\Domain\Auth\Actions\ClaimConvoLabGoogleInviteAction;
use App\Domain\Auth\Actions\ResolveConvoLabGoogleIdentityAction;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

class GooglePasswordRecoveryTest extends ConvoLabBrowserSessionApiTestCase
{
    public function test_invited_google_learner_can_reset_login_change_and_delete(): void
    {
        $email = 'writer@example.com';
        $result = app(ResolveConvoLabGoogleIdentityAction::class)->handle('subject', $email, 'Writer', null, true);
        $this->invite('WELCOME123');
        app(ClaimConvoLabGoogleInviteAction::class)->handle($result->account->convolab_id, 'WELCOME123');
        $user = User::findOrFail($result->account->user_id);
        $this->resetPasswordFor($user);
        $credentials = ['email' => $email, 'password' => 'new-password123'];
        $this->postJson('/api/auth/tokens', $credentials + ['device_name' => 'Phone'])->assertCreated();
        $csrf = $this->csrfSession();
        $login = $this->statefulJson('POST', '/api/convolab/browser/auth/login', $credentials, $csrf)->assertOk();
        $cookies = $this->withAuthenticatedSession($csrf, $login);
        $this->statefulJson('PUT', '/api/convolab/auth/me/password', [
            'current_password' => 'new-password123',
            'password' => 'changed-password456',
            'password_confirmation' => 'changed-password456',
        ], $cookies)->assertNoContent();
        $this->assertTrue(Hash::check('changed-password456', $user->refresh()->convolab_password_hash));
        $this->statefulJson('DELETE', '/api/convolab/auth/me', ['current_password' => 'changed-password456'], $cookies)->assertNoContent();
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_reset_does_not_grant_web_access_before_claim(): void
    {
        $result = app(ResolveConvoLabGoogleIdentityAction::class)->handle('pending', 'pending@example.com', 'Pending', null, true);
        $user = User::findOrFail($result->account->user_id);
        $this->resetPasswordFor($user);
        $this->assertNull($user->refresh()->convolab_password_hash);
    }

    private function resetPasswordFor(User $user): void
    {
        $this->postJson('/api/auth/password/reset', [
            'email' => $user->email, 'token' => Password::broker()->createToken($user),
            'password' => 'new-password123', 'password_confirmation' => 'new-password123',
        ])->assertNoContent();
    }
}
