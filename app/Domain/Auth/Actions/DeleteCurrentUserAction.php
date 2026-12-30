<?php

namespace App\Domain\Auth\Actions;

use App\Domain\Admin\Models\AdminInviteCode;
use App\Domain\Admin\Models\ConvoLabBetaRequest;
use App\Domain\Auth\Exceptions\InvalidCurrentPasswordException;
use App\Domain\Journal\Actions\DeleteJournalAccountAudio;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class DeleteCurrentUserAction
{
    public function __construct(private readonly DeleteJournalAccountAudio $journalAudio) {}

    public function handle(User $user, string $currentPassword): void
    {
        DB::transaction(function () use ($currentPassword, $user): void {
            $lockedUser = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! Hash::check($currentPassword, $lockedUser->password)) {
                throw new InvalidCurrentPasswordException;
            }

            // Polymorphic tokens and database sessions have no cascading user foreign key.
            $lockedUser->tokens()->delete();
            DB::table('sessions')->where('user_id', $lockedUser->getKey())->delete();
            DB::table('password_reset_tokens')->where('email', $lockedUser->email)->delete();

            $this->forgetBetaRequest($lockedUser);

            // Cleanup failure leaves the account available for an authenticated retry.
            // Already-removed audio is regenerable if a later database operation rolls back.
            $this->journalAudio->handle((int) $lockedUser->getKey());

            // Domain-owned rows use user foreign keys with ON DELETE CASCADE.
            $lockedUser->delete();
        });
    }

    private function forgetBetaRequest(User $user): void
    {
        // A claimed code proves the link even before verification or after an email change.
        $claimed = AdminInviteCode::where('used_by', $user->getKey())->select('id');
        $requests = ConvoLabBetaRequest::whereIn('invite_code_id', $claimed);
        if ($user->email_verified_at !== null) {
            $requests->orWhere('email', Str::lower(trim($user->email)));
        }
        $requests->delete();
    }
}
