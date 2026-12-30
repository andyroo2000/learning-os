<?php

namespace App\Domain\Journal\Actions;

use App\Domain\Journal\Exceptions\JournalVersionConflict;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\Journal\Support\JournalDeletionPreview;
use App\Domain\Journal\Support\JournalWriteTransaction;
use App\Support\Identifiers\CanonicalUlid;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

final class DeleteJournalEntry
{
    public function handle(int $userId, string $id, int $expectedVersion, ?string $expectedConversationRevision = null): void
    {
        $id = CanonicalUlid::normalize($id);
        Validator::make(compact('id', 'expectedVersion', 'expectedConversationRevision'), [
            'expectedConversationRevision' => ['nullable', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            'id' => ['required', 'ulid'],
            'expectedVersion' => ['integer', 'min:1', 'max:2147483647'],
        ])->validate();
        $ids = JournalWriteTransaction::run($userId, function () use ($userId, $id, $expectedVersion, $expectedConversationRevision): array {
            $entry = JournalEntry::withTrashed()->lockForUpdate()->findOrFail($id);
            $this->checkPreview($entry, $userId, $expectedVersion, $expectedConversationRevision);

            return $this->deleteConversation($entry);
        });
        foreach ($ids as $deletedId) {
            abort_unless(Storage::disk('local')->deleteDirectory('journal/'.$deletedId), 503, 'Audio cleanup failed. Please retry deleting this entry.');
        }
    }

    private function checkPreview(JournalEntry $entry, int $userId, int $expectedVersion, ?string $expectedConversationRevision): void
    {
        if ($entry->user_id !== $userId || $entry->root_entry_id !== null) {
            throw new ModelNotFoundException;
        }
        if ($entry->trashed()) {
            return;
        }
        if ($entry->version !== $expectedVersion) {
            throw new JournalVersionConflict;
        }

        if ($expectedConversationRevision !== null) {
            $this->checkRevision($entry, $expectedConversationRevision);
        }
    }

    private function checkRevision(JournalEntry $entry, string $expectedConversationRevision): void
    {
        $preview = JournalDeletionPreview::forRoot($entry, locking: true);
        if ($preview['revision'] !== $expectedConversationRevision) {
            throw new JournalVersionConflict('This conversation changed. Review the latest writing before deleting.');
        }
    }

    private function deleteConversation(JournalEntry $entry): array
    {
        // Retain tombstones so a retry also retries audio cleanup for every child.
        $entries = JournalEntry::withTrashed()->where('user_id', $entry->user_id)
            ->where(fn ($query) => $query->where('id', $entry->id)->orWhere('root_entry_id', $entry->id))
            ->lockForUpdate()->get();
        foreach ($entries as $item) {
            if (! $item->trashed()) {
                $item->delete();
            }
        }

        return $entries->pluck('id')->all();
    }
}
