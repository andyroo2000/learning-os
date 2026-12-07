<?php

namespace Tests\Feature\Study;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeOfflineReportTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_report_upload_can_be_late_and_retry_after_lease_cleanup(): void
    {
        $f = $this->prepared();
        $reportedAt = now()->addSeconds(2)->toJSON();
        $this->travelTo(Carbon::parse($f['lease']['expiresAt'])->addDay());
        $response = $this->postJson($f['report'], compact('reportedAt'))->assertOk()->assertJsonPath('outcome.suppressed', true)->json();
        $ledger = DB::table('cloze_exposure_events')->where('kind', 'report')->sole();
        $this->assertSame($reportedAt, Carbon::parse($ledger->occurred_at, 'UTC')->toJSON());
        $this->assertDatabaseCount('card_review_events', 0);
        $this->postJson($f['report'].'a', ['reportedAt' => now()->toJSON()])->assertUnprocessable();
        $this->postJson($f['base'].'/attempts/'.$f['event']['attemptId'].'/reports/'.$this->id(), ['reportedAt' => now()->toJSON()])
            ->assertConflict()->assertJsonPath('reason', 'report_expired');
        DB::table('cloze_offline_leases')->where('id', $f['lease']['id'])->delete();
        $this->postJson($f['report'], compact('reportedAt'))->assertExactJson($response);
        $this->postJson($f['base'].'/attempts/'.$f['event']['attemptId'].'/reports/'.$this->id(), compact('reportedAt'))
            ->assertConflict()->assertJsonPath('reason', 'report_expired');
        DB::table('cloze_pilot_targets')->where('id', $f['target']->id)->delete();
        $this->assertDatabaseCount('cloze_report_receipts', 0);
    }

    public function test_reported_attempt_cannot_later_introduce_or_grade_the_card(): void
    {
        $f = $this->prepared();
        $this->postJson($f['report'], ['reportedAt' => now()->toJSON()])->assertOk();
        $this->travel(1)->seconds();
        $grade = [...$f['event'], 'id' => $this->id(), 'revealedAt' => now()->toJSON(), 'reviewedAt' => now()->toJSON(), 'rating' => 'good'];
        $this->postJson($f['events'], $grade)->assertOk()->assertJsonPath('outcome.status', 'practice')
            ->assertJsonPath('outcome.reason', 'stale_content');
        $this->assertDatabaseCount('card_review_events', 0);
        $this->assertNull($f['production']->fresh()->introduced_at);
    }

    public function test_a_report_waits_for_its_parent_and_cannot_reuse_another_attempts_receipt(): void
    {
        $f = $this->prepared();
        $missing = $this->id();
        $this->postJson(str_replace($f['event']['attemptId'], $missing, $f['report']), ['reportedAt' => now()->toJSON()])
            ->assertNotFound();
        $input = ['reportedAt' => now()->toJSON()];
        $this->postJson($f['report'], $input)->assertOk();
        $this->postJson(str_replace($f['event']['attemptId'], $missing, $f['report']), $input)
            ->assertConflict()->assertJsonPath('reason', 'report_changed');
        $this->assertDatabaseCount('cloze_report_receipts', 1);
    }

    private function prepared(): array
    {
        $this->travelTo(Carbon::parse('2026-12-07T12:00:00.123Z'));
        $f = $this->pilot();
        $f['production']->forceFill(['new_queue_position' => 0])->saveOrFail();
        $base = '/api/study/cloze-pilot/'.$f['target']->id;
        $lease = $this->postJson($base.'/offline/'.$this->id())->assertOk()->json('lease');
        $this->postJson($base.'/offline/'.$lease['id'].'/introductions/'.$this->id(), ['cardId' => $f['production']->id])->assertOk();
        $context = $lease['snapshot']['contexts'][0];
        $event = ['id' => $this->id(), 'attemptId' => $this->id(), 'cardId' => $f['production']->id,
            'contextId' => $context['id'], 'contextRevision' => $context['revision'], 'kind' => 'lesson',
            'shownAt' => now()->toJSON(), 'timeZone' => $f['target']->time_zone];
        $events = $base.'/offline/'.$lease['id'].'/events';
        $this->postJson($events, $event)->assertOk();
        $report = $base.'/attempts/'.$event['attemptId'].'/reports/'.$this->id();

        return [...$f, ...compact('base', 'lease', 'event', 'events', 'report')];
    }

    private function id(): string
    {
        return strtolower((string) Str::ulid());
    }
}
