<?php

namespace Tests\Feature\Study;

use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ClozePolicyEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeLearningEvidenceTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_retirement_needs_distinct_days_contexts_and_a_week_then_survives_production_lapse(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $contexts = ClozePilotContext::query()->where('target_id', $target->id)->get()->keyBy('id');
        $evidence = new ClozePolicyEvidence($target, $contexts);
        $ids = $contexts->keys()->all();
        $evidence->accept($this->attempt($card->id, $ids[0], '2026-12-01', 'hard'));
        $evidence->accept($this->attempt($card->id, $ids[1], '2026-12-01', 'easy'));
        $this->assertFalse($evidence->state()['diverse']);
        $evidence->accept($this->attempt($card->id, $ids[1], '2026-12-03', 'good'));
        $this->assertTrue($evidence->state()['diverse']);
        $evidence->accept($this->attempt($card->id, $ids[0], '2026-12-07', 'easy'));
        $this->assertFalse($evidence->state()['productionReady']);
        $evidence->accept($this->attempt($card->id, $ids[0], '2026-12-08', 'hard'));
        $this->assertTrue($evidence->state()['meaningRetirementEarned']);
        $obsoleteFailure = $this->attempt($card->id, $ids[1], '2026-12-09', 'again');
        $obsoleteFailure->evidence_version = 0;
        $evidence->accept($obsoleteFailure);
        $this->assertFalse($evidence->state()['diverse']);
        $this->assertFalse($evidence->state()['productionReady']);
        $this->assertTrue($evidence->state()['meaningRetirementEarned']);
    }

    public function test_priming_relearning_and_changed_objective_do_not_qualify(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $contexts = ClozePilotContext::query()->where('target_id', $target->id)->get()->keyBy('id');
        $evidence = new ClozePolicyEvidence($target, $contexts);
        $ids = $contexts->keys()->all();
        foreach (['primed', 'practice', 'same_day_relearning'] as $index => $flag) {
            $attempt = $this->attempt($card->id, $ids[$index], '2026-12-0'.($index + 1), 'good');
            $attempt->$flag = true;
            $evidence->accept($attempt);
        }
        $old = $this->attempt($card->id, $ids[1], '2026-12-09', 'good');
        $old->evidence_version = 0;
        $evidence->accept($old);
        $this->assertFalse($evidence->state()['diverse']);
        $this->assertFalse($evidence->state()['meaningRetirementEarned']);
    }

    public function test_audio_retirement_requires_its_own_unprimed_gap_and_post_activation_review(): void
    {
        ['target' => $target, 'production' => $card, 'recognition' => $audio] = $this->pilot();
        $target->policy_settings = ['roles' => [$audio->id => 'audio']];
        $target->production_activated_at = Carbon::parse('2026-12-01T12:00:00Z');
        $contexts = ClozePilotContext::query()->where('target_id', $target->id)->get()->keyBy('id');
        $evidence = new ClozePolicyEvidence($target, $contexts);
        $ids = $contexts->keys()->all();
        foreach (['01', '03', '08'] as $index => $day) {
            $evidence->accept($this->attempt($card->id, $ids[$index], '2026-12-'.$day, 'hard'));
        }
        foreach (['09', '11', '18'] as $day) {
            $attempt = $this->attempt($audio->id, null, '2026-12-'.$day, 'good');
            $attempt->previous_family_exposed_at = $attempt->reviewed_at->copy()->subDay();
            $evidence->accept($attempt);
        }
        $this->assertFalse($evidence->state()['audioRetirementEarned']);
        $last = $this->attempt($audio->id, null, '2026-12-25', 'hard');
        $last->previous_family_exposed_at = Carbon::parse('2026-12-18T12:00:00Z');
        $evidence->accept($last);
        $this->assertTrue($evidence->state()['audioRetirementEarned']);
    }

    private function attempt(string $cardId, ?string $contextId, string $day, string $grade): ClozePilotAttempt
    {
        $attempt = new ClozePilotAttempt;
        $attempt->forceFill(['card_id' => $cardId, 'context_id' => $contextId, 'study_day' => $day,
            'reviewed_at' => $day.'T12:00:00Z', 'grade' => $grade, 'evidence_version' => 1]);

        return $attempt;
    }
}
