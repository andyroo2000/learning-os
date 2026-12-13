<?php

namespace App\Domain\Journal\Actions;

use App\Domain\Journal\Enums\JournalFeedbackLevel;
use App\Domain\Journal\Enums\JournalTutor;
use App\Domain\Journal\Support\JournalWriteTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class SaveJournalTutor
{
    public function handle(int $userId, array $input): void
    {
        $data = Validator::make($input, [
            'tutorId' => ['required_without:feedbackLevel', 'filled', 'string', Rule::enum(JournalTutor::class)],
            'feedbackLevel' => ['required_without:tutorId', 'filled', 'string', Rule::enum(JournalFeedbackLevel::class)],
        ])->validate();

        $changes = array_filter([
            'tutor_id' => $data['tutorId'] ?? null,
            'feedback_level' => $data['feedbackLevel'] ?? null,
        ]);
        // Defaults apply only on insert. A tutor-only save from an older client must preserve feedback.
        JournalWriteTransaction::run($userId, fn () => DB::table('journal_tutor_preferences')->upsert(
            ['user_id' => $userId, 'tutor_id' => JournalTutor::Hana->value, ...$changes],
            ['user_id'], array_keys($changes)
        ));
    }
}
