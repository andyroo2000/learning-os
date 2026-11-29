<?php

namespace App\Domain\JournalPractice\Actions;

use App\Domain\Journal\Enums\JournalAnalysisStatus;
use App\Domain\Journal\Models\JournalAnalysis;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\Journal\Support\JournalWriteTransaction;
use App\Domain\JournalPractice\Models\PracticeOperation;
use App\Domain\JournalPractice\Models\PracticeSession;
use App\Domain\JournalPractice\Support\PracticeState;
use App\Support\Identifiers\CanonicalUlid;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class PreparePractice
{
    public function handle(JournalEntry $entry, string $analysisId): PracticeSession
    {
        Validator::make(['id' => $analysisId], ['id' => ['required', 'ulid']])->validate();
        $analysisId = CanonicalUlid::normalize($analysisId);
        $session = JournalWriteTransaction::run($entry->user_id, function () use ($entry, $analysisId): PracticeSession {
            JournalEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();
            $analysis = JournalAnalysis::where('entry_id', $entry->id)->findOrFail($analysisId);
            abort_unless($analysis->status === JournalAnalysisStatus::Ready, 409, 'Finish correcting this entry before practicing.');
            $existing = PracticeSession::where('analysis_id', $analysisId)->first();
            if ($existing !== null) {
                return $existing;
            }

            return $this->create($entry, $analysis);
        });
        $operation = PracticeOperation::find($session->pending_id);
        if ($operation?->status === 'queued') {
            PracticeDispatch::send($operation);
        }

        return $session->fresh();
    }

    private function create(JournalEntry $entry, JournalAnalysis $analysis): PracticeSession
    {
        $session = new PracticeSession;
        $session->forceFill(['user_id' => $entry->user_id, 'entry_id' => $entry->id, 'analysis_id' => $analysis->id,
            'source' => ['body' => $analysis->source_body, 'segments' => $analysis->result['segments']],
            'state' => PracticeState::initial(), 'version' => 1, 'pending_id' => (string) Str::uuid()])->save();
        $operation = new PracticeOperation;
        $operation->forceFill(['id' => $session->pending_id, 'session_id' => $session->id, 'stage' => 'topics',
            'status' => 'queued', 'repairs' => 0, 'attempt' => 1, 'input' => ['action' => 'prepare']])->save();

        return $session;
    }
}
