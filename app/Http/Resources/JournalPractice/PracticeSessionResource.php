<?php

namespace App\Http\Resources\JournalPractice;

use App\Domain\Journal\Models\JournalAnalysis;
use App\Domain\JournalPractice\Models\PracticeOperation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PracticeSessionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $state = $this->state;
        // Rubrics, prior sample answers and the source diary never leave the server.
        unset($state['aheadId'], $state['priorExercises'], $state['lesson']['exercise']['rubric']);
        foreach ($state['topics'] as &$topic) {
            unset($topic['starterObjective']);
        }
        $operation = PracticeOperation::find($this->pending_id);

        return ['id' => $this->id, 'entryId' => $this->entry_id, 'analysisId' => $this->analysis_id,
            'version' => $this->version, 'state' => $state,
            'replyRevision' => (int) JournalAnalysis::whereKey($this->analysis_id)->value('reply_revision'),
            'busy' => $operation !== null && in_array($operation->status, ['queued', 'running'], true),
            'error' => $operation?->error, 'pendingText' => $operation?->input['text'] ?? null,
            'updatedAt' => $this->updated_at->toISOString()];
    }
}
