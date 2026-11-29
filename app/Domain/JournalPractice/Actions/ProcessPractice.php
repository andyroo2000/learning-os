<?php

namespace App\Domain\JournalPractice\Actions;

use App\Domain\Journal\Support\JournalUsage;
use App\Domain\JournalPractice\Models\PracticeOperation;
use App\Domain\JournalPractice\Services\PracticeProvider;
use App\Domain\JournalPractice\Support\PracticeContext;
use App\Domain\JournalPractice\Support\PracticeOutput;
use Throwable;

final class ProcessPractice
{
    public function __construct(private PracticeProvider $provider, private PracticeCompletion $completion) {}

    public function handle(string $id, string $stage, int $repairs, int $attempt): void
    {
        $claimed = PracticeOperation::whereKey($id)->where('stage', $stage)->where('repairs', $repairs)->where('attempt', $attempt)
            ->where('status', 'queued')->update(['status' => 'running']);
        if ($claimed !== 1) {
            return;
        }
        $operation = PracticeOperation::find($id);
        if ($operation?->session?->entry === null) {
            PracticeDispatch::fail($id, $stage, $repairs, $attempt);

            return;
        }
        $session = $operation->session;
        if (! in_array($id, [$session->pending_id, $session->state['aheadId'] ?? null], true)) {
            return;
        }
        try {
            $category = empty($operation->input['lookahead']) ? 'journal.practice.' : 'journal.practice.ahead.';
            $output = JournalUsage::entry($operation->session->entry, $category.$stage,
                fn () => $this->provider->generate($stage, PracticeContext::forOperation($operation)));
            $validated = PracticeOutput::validate($operation, $output);
            $next = $this->completion->handle($operation, $validated);
            if ($next !== null) {
                PracticeDispatch::send($next);
            }
        } catch (Throwable $error) {
            PracticeDispatch::fail($id, $stage, $repairs, $attempt);
            report($error);
        }
    }
}
