<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozeSuccessRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeOfflinePolicyProjectionTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_snapshot_separates_learning_policy_from_manual_and_source_eligibility(): void
    {
        ['target' => $target, 'recognition' => $sibling] = $this->pilot();
        $this->putJson('/api/study/cloze-pilot/'.$target->id.'/policy', [
            'expectedVersion' => 0, 'settings' => ['roles' => [$sibling->id => 'audio']],
        ])->assertOk();
        $lease = $this->postJson('/api/study/cloze-pilot/'.$target->id.'/offline/'.strtolower((string) Str::ulid()))
            ->assertOk()->json('lease.snapshot');
        $this->assertSame(['version' => 1, 'productionActive' => true, 'activatedAt' => null], $lease['policyProjection']);
        $available = collect($lease['target']['cards'])->firstWhere('id', $sibling->id);
        $this->assertSame('production_first', $available['policyReason']);
        $this->assertNull($available['availableAt']);
        $this->assertNotNull(collect($lease['cards'])->firstWhere('id', $sibling->id)['availableWithoutPolicyAt']);
        $sibling->forceFill(['study_status' => CardStudyStatus::Suspended])->saveOrFail();
        $next = $this->postJson('/api/study/cloze-pilot/'.$target->id.'/offline/'.strtolower((string) Str::ulid()))
            ->assertOk()->json('lease.snapshot');
        $this->assertNull(collect($next['cards'])->firstWhere('id', $sibling->id)['availableWithoutPolicyAt']);
        $this->assertDatabaseCount('cloze_exposure_events', 0);
    }

    public function test_evidence_continuation_preserves_success_after_lapse_but_resets_listening_gap(): void
    {
        $run = new ClozeSuccessRun;
        $first = $this->attempt('2026-11-01T12:00:00Z', 'hard');
        $first->previous_family_exposed_at = Carbon::parse('2026-10-24T12:00:00Z');
        $run->accept($first);
        $run->accept($this->attempt('2026-11-02T12:00:00Z', 'good'));
        $state = $run->continuation();
        $this->assertTrue($state['hasSuccess']);
        $this->assertTrue($state['hasListeningGap']);
        $this->assertSame(2, $state['dayCount']);
        $run->accept($this->attempt('2026-11-03T12:00:00Z', 'again'));
        $after = $run->continuation();
        $this->assertTrue($after['hasSuccess']);
        $this->assertFalse($after['hasListeningGap']);
        $this->assertSame(0, $after['dayCount']);
    }

    public function test_same_day_extra_success_cannot_add_a_listening_gap(): void
    {
        $run = new ClozeSuccessRun;
        $run->accept($this->attempt('2026-11-01T12:00:00Z', 'good'));
        $second = $this->attempt('2026-11-01T13:00:00Z', 'easy');
        $second->previous_family_exposed_at = Carbon::parse('2026-10-20T12:00:00Z');
        $run->accept($second);
        $this->assertFalse($run->continuation()['hasListeningGap']);
        $this->assertSame(1, $run->continuation()['dayCount']);
    }

    public function test_fresh_lease_exports_both_recognition_continuations_without_exposure(): void
    {
        ['target' => $target] = $this->pilot();
        $state = $this->postJson('/api/study/cloze-pilot/'.$target->id.'/offline/'.strtolower((string) Str::ulid()))
            ->assertOk()->json('lease.snapshot.target.evidence');
        foreach (['recognitionRun', 'audioRun'] as $key) {
            $this->assertSame((new ClozeSuccessRun)->continuation(), $state[$key]);
        }
        $this->assertDatabaseCount('cloze_exposure_events', 0);
    }

    private function attempt(string $at, string $grade): ClozePilotAttempt
    {
        return (new ClozePilotAttempt)->forceFill(['reviewed_at' => $at, 'grade' => $grade,
            'study_day' => substr($at, 0, 10), 'same_day_relearning' => false, 'practice' => false,
            'initial_learning' => false, 'primed' => false]);
    }
}
