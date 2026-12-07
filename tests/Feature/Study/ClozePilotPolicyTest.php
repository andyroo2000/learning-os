<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotEligibility;
use App\Domain\Study\ClozePilot\ClozePilotRotation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozePilotPolicyTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_each_cycle_covers_three_contexts_without_a_boundary_repeat(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $card->study_status = CardStudyStatus::Review;
        $rotation = app(ClozePilotRotation::class);
        $previous = null;
        for ($cycle = 0; $cycle < 4; $cycle++) {
            $ids = DB::transaction(fn () => [
                $rotation->next($target, $card)->id,
                $rotation->next($target, $card)->id,
                $rotation->next($target, $card)->id,
            ]);
            $this->assertCount(3, array_unique($ids));
            $this->assertNotSame($previous, $ids[0]);
            $previous = $ids[2];
        }
    }

    public function test_dst_requires_both_elapsed_time_and_a_new_local_day_without_changing_due_date(): void
    {
        $this->travelTo(Carbon::parse('2026-11-01T04:30:00Z'));
        ['target' => $target, 'recognition' => $sibling] = $this->pilot();
        $this->beginPilot($target->id);
        $available = ClozePilotEligibility::availableAt($sibling->fresh(), $target);
        $this->assertSame('2026-11-02T05:00:00+00:00', $available->toIso8601String());
        $this->assertNull($sibling->fresh()->due_at);
        $this->assertSame(CardStudyStatus::New, $sibling->fresh()->study_status);
    }

    public function test_near_midnight_exposure_still_requires_24_hours(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07T04:59:00Z'));
        ['target' => $target, 'recognition' => $sibling] = $this->pilot();
        $this->beginPilot($target->id);
        $this->assertSame('2026-12-08T04:59:00+00:00', ClozePilotEligibility::availableAt($sibling->fresh(), $target)->toIso8601String());
    }

    public function test_undo_retains_exposure_and_does_not_allow_retry_to_reapply_the_grade(): void
    {
        ['target' => $target, 'recognition' => $sibling, 'production' => $card] = $this->pilot();
        $attempt = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'easy')->assertOk();
        $available = ClozePilotEligibility::availableAt($sibling->fresh(), $target)->toJSON();
        $this->deleteJson('/api/card-review-events/'.$attempt['id'])->assertOk();
        $this->assertSame(CardStudyStatus::New, $card->fresh()->study_status);
        $this->assertNotNull(ClozePilotAttempt::findOrFail($attempt['id'])->exposed_at);
        $this->assertSame($available, ClozePilotEligibility::availableAt($sibling->fresh(), $target)->toJSON());
        $this->actOnPilot($target->id, $attempt['id'], 'easy')->assertConflict();
    }

    public function test_bury_preserves_due_date_and_exposure_until_the_next_local_day(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $attempt = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $attempt['id'], 'bury')->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'bury')->assertOk();
        $this->postJson('/api/study/cloze-pilot/'.$target->id.'/begin')->assertOk()->assertJsonPath('attempt', null);
        $this->assertNull($card->fresh()->due_at);
        $this->assertNull($card->fresh()->introduced_at);
    }
}
