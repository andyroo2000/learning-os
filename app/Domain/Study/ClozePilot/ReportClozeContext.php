<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Study\ClozeOffline\ClozeReconciliationHistory;
use App\Domain\Study\ClozeOffline\ReconcileClozeExposures;
use Illuminate\Support\Str;

final class ReportClozeContext
{
    public function __construct(private readonly ClozePilotAccess $access, private readonly ReconcileClozeExposures $reconcile) {}

    public function handle(int $userId, string $targetId, string $attemptId, array $input): array
    {
        abort_unless(Str::isUlid(trim($attemptId)), 404);
        $attemptId = strtolower(trim($attemptId));
        $input = ClozeReportInput::validate($input);
        $id = $input['id'];
        unset($input['id']);

        return $this->access->locked($userId, $targetId, function (ClozePilotTarget $target) use ($attemptId, $id, $input): array {
            $receipt = ClozeReportReceipt::query()->find($id);
            if ($receipt !== null) {
                return $this->retry($receipt, $target, $attemptId, $input);
            }
            $attempt = ClozePilotAttempt::query()->where('target_id', $target->id)->whereKey($attemptId)->firstOrFail();
            abort_unless(ClozePilotCards::forTarget($target, true)->contains('id', $attempt->card_id), 404);
            $at = ClozeReportWindow::validate($attempt, $input);
            $suppressed = $this->suppress($attempt);
            $attempt->status = 'reported';
            ClozeTimedExposure::append($attempt, $target, $at, 'report');
            $invalidated = $this->reconcile->handle($target, ClozeReconciliationHistory::since($target, $at));
            app(RefreshClozePolicy::class)->handle($target);
            $outcome = ['activityId' => $id, 'attemptId' => $attemptId, 'contextId' => $attempt->context_id,
                'status' => 'reported', 'suppressed' => $suppressed, 'invalidatedReviewIds' => $invalidated];
            $receipt = new ClozeReportReceipt;
            $receipt->forceFill(['id' => $id, 'target_id' => $target->id, 'attempt_id' => $attemptId,
                'input' => $input, 'outcome' => $outcome, 'created_at' => now()])->saveOrFail();

            return $outcome;
        });
    }

    private function retry(ClozeReportReceipt $receipt, ClozePilotTarget $target, string $attemptId, array $input): array
    {
        abort_unless($receipt->target_id === $target->id, 404);
        if ($receipt->attempt_id !== $attemptId || $receipt->input !== $input) {
            throw new ClozePilotConflict('report_changed', 'Use a new identity for each report.');
        }

        return $receipt->outcome;
    }

    private function suppress(ClozePilotAttempt $attempt): bool
    {
        $context = ClozePilotContext::query()->where('target_id', $attempt->target_id)->findOrFail($attempt->context_id);
        // A delayed report describes the frozen revision, not a subsequently repaired example.
        if ($context->revision !== $attempt->context_revision) {
            return false;
        }
        if ($context->disabled_at === null) {
            app(ClozeContextEditor::class)->disable($context);
        }

        return true;
    }
}
