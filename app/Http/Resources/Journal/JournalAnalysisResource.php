<?php

namespace App\Http\Resources\Journal;

use App\Domain\Journal\Enums\JournalAnalysisStatus;
use App\Domain\Journal\Models\JournalReply;
use App\Domain\Journal\Support\JournalDocumentState;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class JournalAnalysisResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $reply = JournalReply::where('analysis_id', $this->id)->find($this->current_reply_id);

        $stalled = $this->resource->stalled();

        return [
            'id' => $this->id,
            'sourceVersion' => $this->source_version,
            'status' => $stalled ? JournalAnalysisStatus::Failed->value : $this->status->value,
            'result' => $this->status === JournalAnalysisStatus::Ready ? array_diff_key($this->result ?? [], ['document' => true, 'previousDocument' => true, 'documentReadings' => true]) : null,
            'error' => $stalled ? 'Feedback is taking longer than expected. Your writing is saved.' : ($this->status === JournalAnalysisStatus::Failed ? $this->error_message : null),
            'correctedDocument' => $this->status === JournalAnalysisStatus::Ready ? JournalDocumentState::payload($this->resource) : null,
            'replyRevision' => $this->reply_revision,
            'currentReply' => $reply === null ? null : new JournalReplyResource($reply),
            'pendingReplyId' => $this->pending_reply_id,
            'updatedAt' => $this->updated_at->toISOString(),
        ];
    }
}
