<?php

namespace App\Domain\Journal\Support;

use App\Domain\Journal\Models\JournalAnalysis;
use App\Domain\Journal\Models\JournalClarification;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\JournalPractice\Models\PracticeSession;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final class JournalDeletionPreview
{
    public static function forRoot(JournalEntry $root, bool $locking = false): array
    {
        if ($root->root_entry_id !== null || $root->trashed()) {
            throw new ModelNotFoundException;
        }

        // Delete already holds the owner and root locks before locking dependent rows.
        $children = JournalEntry::where('user_id', $root->user_id)->where('root_entry_id', $root->id)
            ->orderBy('id')->when($locking, fn ($query) => $query->lockForUpdate())->pluck('version', 'id');
        $ids = [$root->id, ...$children->keys()->all()];
        $analyses = JournalAnalysis::whereIn('entry_id', $ids)->orderBy('id')
            ->when($locking, fn ($query) => $query->lockForUpdate())->toBase()->get(['id', 'status', 'reply_revision', 'pending_reply_id']);
        $clarifications = JournalClarification::whereIn('entry_id', $ids)->orderBy('id')
            ->when($locking, fn ($query) => $query->lockForUpdate())->toBase()->get(['id', 'status', 'revision']);
        $practice = PracticeSession::whereIn('entry_id', $ids)->orderBy('id')
            ->when($locking, fn ($query) => $query->lockForUpdate())->toBase()->get(['id', 'version', 'pending_id']);

        // Only revision metadata enters the comparison. Never serialize writing into a confirmation.
        $state = [$root->id, $root->version, $children, $analyses, $clarifications, $practice];

        return [
            'version' => $root->version,
            'replyCount' => $children->count(),
            'practiceCount' => $practice->count(),
            'revision' => hash('sha256', json_encode($state, JSON_THROW_ON_ERROR)),
        ];
    }
}
