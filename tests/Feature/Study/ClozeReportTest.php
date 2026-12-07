<?php

namespace Tests\Feature\Study;

use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ReportClozeContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeReportTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_report_suppresses_the_frozen_context_without_grading_and_retries_exactly(): void
    {
        $f = $this->pilot();
        $before = $f['production']->fresh()->getAttributes();
        $attempt = $this->beginPilot($f['target']->id);
        $url = $this->url($f['target']->id, $attempt['id']);
        $input = ['reportedAt' => now()->toJSON()];
        $response = $this->postJson($url, $input)->assertOk()->assertJsonPath('outcome.status', 'reported')
            ->assertJsonPath('outcome.suppressed', true)->json();
        $context = ClozePilotContext::findOrFail($attempt['contextId']);
        $version = $context->editor_version;
        $this->assertNotNull($context->disabled_at);
        $ledger = DB::table('cloze_exposure_events')->get();
        $this->travel(1)->days();
        $this->postJson($url, $input)->assertExactJson($response);
        $this->assertEquals($ledger, DB::table('cloze_exposure_events')->get());
        $this->assertSame($version, $context->fresh()->editor_version);
        $this->assertSame($before['scheduler_state'], $f['production']->fresh()->getAttributes()['scheduler_state']);
        $this->assertDatabaseCount('card_review_events', 0);
        $this->postJson($url, ['reportedAt' => now()->toJSON()])->assertConflict()->assertJsonPath('reason', 'report_changed');
        $this->actingAs(User::factory()->create());
        $this->postJson($url, $input)->assertNotFound();
    }

    public function test_delayed_report_does_not_disable_a_repaired_revision(): void
    {
        $f = $this->pilot();
        $attempt = $this->beginPilot($f['target']->id);
        $context = ClozePilotContext::findOrFail($attempt['contextId']);
        $context->increment('revision');
        $response = $this->postJson($this->url($f['target']->id, $attempt['id']), ['reportedAt' => now()->toJSON()]);
        $response->assertOk()->assertJsonPath('outcome.suppressed', false);
        $this->assertNull($context->fresh()->disabled_at);
        $this->assertSame($attempt['contextId'], $response->json('outcome.contextId'));
        $this->assertDatabaseCount('cloze_report_receipts', 1);
        $this->assertDatabaseCount('card_review_events', 0);
    }

    public function test_invalid_timestamps_and_completed_attempts_have_no_report_side_effects(): void
    {
        $f = $this->pilot();
        $attempt = $this->beginPilot($f['target']->id);
        $url = $this->url($f['target']->id, $attempt['id']);
        foreach ([null, 123, [], 'tomorrow', '2026-12-07T12:00:00'] as $value) {
            $this->postJson($url, ['reportedAt' => $value])->assertUnprocessable();
        }
        foreach ([now()->subMinute(), now()->addMinute()] as $at) {
            $this->postJson($url, ['reportedAt' => $at->toJSON()])->assertConflict();
        }
        $this->actOnPilot($f['target']->id, $attempt['id'], 'reveal')->assertOk();
        $this->actOnPilot($f['target']->id, $attempt['id'], 'good')->assertOk();
        $this->postJson($url, ['reportedAt' => now()->toJSON()])->assertConflict()->assertJsonPath('reason', 'closed_attempt');
        $this->assertDatabaseCount('cloze_report_receipts', 0);
        $this->assertNull(ClozePilotContext::findOrFail($attempt['contextId'])->disabled_at);
    }

    public function test_direct_reports_normalize_route_ids_and_validate_before_writing(): void
    {
        $f = $this->pilot();
        $attempt = $this->beginPilot($f['target']->id);
        $input = ['id' => strtoupper($this->id()), 'reportedAt' => now()->toJSON()];
        $action = app(ReportClozeContext::class);
        $outcome = $action->handle($f['user']->id, strtoupper($f['target']->id), strtoupper($attempt['id']), $input);
        $this->assertSame(strtolower($input['id']), $outcome['activityId']);
        $this->assertSame($outcome, $action->handle($f['user']->id, $f['target']->id, $attempt['id'], $input));
        $this->expectException(ValidationException::class);
        $action->handle($f['user']->id, $f['target']->id, $attempt['id'], ['id' => $this->id(), 'reportedAt' => 'bad']);
    }

    public function test_late_report_reconciles_a_review_primed_by_the_reported_example(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07T12:00:00.123Z'));
        $f = $this->pilot();
        $base = '/api/study/cloze-pilot/'.$f['target']->id;
        $practice = $this->id();
        $this->postJson($base.'/activities/'.$practice, ['kind' => 'practice', 'cardId' => $f['production']->id])->assertOk();
        $this->travel(25)->hours();
        $reportedAt = now()->toJSON();
        $this->travel(1)->minutes();
        $attempt = $this->postJson($base.'/begin', ['cardId' => $f['recognition']->id])->assertOk()->json('attempt');
        $this->assertNotNull($attempt);
        $this->actOnPilot($f['target']->id, $attempt['id'], 'reveal')->assertOk();
        $this->actOnPilot($f['target']->id, $attempt['id'], 'good')->assertOk()->assertJsonPath('attempt.status', 'graded');
        $this->postJson($this->url($f['target']->id, $practice), compact('reportedAt'))->assertOk()
            ->assertJsonPath('outcome.invalidatedReviewIds', [$attempt['id']]);
        $this->assertDatabaseMissing('card_review_events', ['id' => $attempt['id']]);
        $this->assertSame('practice', ClozePilotAttempt::findOrFail($attempt['id'])->status);
    }

    private function url(string $target, string $attempt): string
    {
        return '/api/study/cloze-pilot/'.$target.'/attempts/'.$attempt.'/reports/'.$this->id();
    }

    private function id(): string
    {
        return strtolower((string) Str::ulid());
    }
}
