<?php

namespace Tests\Feature\Study;

use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePlaybackReceipt;
use App\Domain\Study\ClozePilot\RecordClozePlayback;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozePlaybackTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_answer_playback_is_retry_safe_and_does_not_prime_its_own_review(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07T12:00:00.123Z'));
        $fixture = $this->pilot();
        $target = $fixture['target'];
        $attempt = $this->beginPilot($target->id);
        $url = $this->url($target->id, $attempt['id']);
        $input = ['surface' => 'answer', 'playedAt' => now()->subMilliseconds(43)->toJSON()];
        $this->postJson($url, $input)->assertConflict();
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $response = $this->postJson($url, $input)->assertOk()->json();
        $receipt = ClozePlaybackReceipt::query()->sole();
        $this->assertSame($input['playedAt'], $receipt->input['playedAt']);
        $this->assertDatabaseHas('cloze_exposure_events', ['kind' => 'answer_audio', 'occurred_at' => now()->format('Y-m-d H:i:s.v')]);
        $receipt->input = array_reverse($receipt->input, true);
        $receipt->saveOrFail();
        $ledger = DB::table('cloze_exposure_events')->orderBy('id')->get();
        $this->travel(2)->minutes();
        $this->postJson($url, $input)->assertExactJson($response);
        $this->assertEquals($ledger, DB::table('cloze_exposure_events')->orderBy('id')->get());
        $this->postJson($url, [...$input, 'playedAt' => now()->toJSON()])->assertConflict();
        $this->actOnPilot($target->id, $attempt['id'], 'good')->assertOk()->assertJsonPath('attempt.status', 'graded');
        $this->assertDatabaseCount('card_review_events', 1);
        $this->assertSame(1, DB::table('cloze_exposure_events')->where('kind', 'answer_audio')->count());
        $otherAttempt = strtolower((string) Str::ulid());
        $this->postJson('/api/study/cloze-pilot/'.$target->id.'/activities/'.$otherAttempt, ['kind' => 'practice'])->assertOk();
        $this->postJson(str_replace($attempt['id'], $otherAttempt, $url), $input)->assertConflict()->assertJsonPath('reason', 'playback_changed');
        $this->actingAs(User::factory()->create());
        $this->postJson($url, $input)->assertNotFound();
    }

    public function test_online_reveal_accepts_at_most_one_second_of_clock_skew(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07T12:00:00.123Z'));
        $target = $this->pilot()['target'];
        $attempt = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $url = $this->url($target->id, $attempt['id']);
        $this->postJson($url, ['surface' => 'answer', 'playedAt' => now()->subMilliseconds(1001)->toJSON()])
            ->assertConflict()->assertJsonPath('reason', 'playback_outside_review');
        $this->postJson($url, ['surface' => 'answer', 'playedAt' => now()->addSeconds(31)->toJSON()])
            ->assertConflict()->assertJsonPath('reason', 'playback_unavailable');
        $this->postJson($url, ['surface' => 'answer', 'playedAt' => now()->subSecond()->toJSON()])->assertOk();
        $this->assertDatabaseHas('cloze_exposure_events', ['kind' => 'answer_audio', 'occurred_at' => now()->format('Y-m-d H:i:s.v')]);
    }

    public function test_late_playback_invalidates_a_primed_sibling_and_retries_original_acknowledgement(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07T12:00:00.123Z'));
        $fixture = $this->pilot();
        $target = $fixture['target'];
        $first = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $first['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $first['id'], 'good')->assertOk();
        $this->travel(25)->hours();
        $played = now()->toJSON();
        $this->travel(1)->minutes();
        $sibling = $this->postJson('/api/study/cloze-pilot/'.$target->id.'/begin', ['cardId' => $fixture['recognition']->id])
            ->assertOk()->json('attempt');
        $this->assertNotNull($sibling);
        $this->actOnPilot($target->id, $sibling['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $sibling['id'], 'good')->assertOk()->assertJsonPath('attempt.status', 'graded');
        $url = $this->url($target->id, $first['id']);
        $input = ['surface' => 'answer', 'playedAt' => $played];
        $response = $this->postJson($url, $input)->assertOk()->assertJsonPath('outcome.invalidatedReviewIds', [$sibling['id']])->json();
        $this->assertDatabaseMissing('card_review_events', ['id' => $sibling['id']]);
        $this->assertSame('practice', ClozePilotAttempt::findOrFail($sibling['id'])->status);
        $this->postJson($url, $input)->assertExactJson($response);
        $this->assertDatabaseCount('cloze_playback_receipts', 1);
    }

    public function test_invalid_times_media_surfaces_and_foreign_attempts_write_nothing(): void
    {
        $fixture = $this->pilot();
        $attempt = $this->beginPilot($fixture['target']->id);
        $url = $this->url($fixture['target']->id, $attempt['id']);
        foreach ([null, 123, 'tomorrow', '2026-12-07T12:00:00', []] as $invalid) {
            $this->postJson($url, ['surface' => 'answer', 'playedAt' => $invalid])->assertUnprocessable();
        }
        $this->actOnPilot($fixture['target']->id, $attempt['id'], 'reveal')->assertOk();
        foreach ([['prompt', now()->toJSON()], ['answer', now()->addMinutes(1)->toJSON()],
            ['answer', now()->subMinute()->toJSON()]] as [$surface, $playedAt]) {
            $this->postJson($url, compact('surface', 'playedAt'))->assertConflict();
        }
        $this->postJson($this->url($fixture['target']->id, strtolower((string) Str::ulid())),
            ['surface' => 'answer', 'playedAt' => now()->toJSON()])->assertNotFound();
        $this->assertDatabaseCount('cloze_playback_receipts', 0);
        $this->assertSame(0, DB::table('cloze_exposure_events')->where('kind', 'answer_audio')->count());
    }

    public function test_direct_action_validates_dates_and_normalizes_route_identities(): void
    {
        $fixture = $this->pilot();
        $attempt = $this->beginPilot($fixture['target']->id);
        $this->actOnPilot($fixture['target']->id, $attempt['id'], 'reveal')->assertOk();
        $id = strtolower((string) Str::ulid());
        $action = app(RecordClozePlayback::class);
        $input = ['surface' => 'answer', 'playedAt' => now()->toJSON()];
        $outcome = $action->handle($fixture['user']->id, strtoupper($fixture['target']->id), strtoupper($attempt['id']), ['id' => strtoupper($id), ...$input]);
        $this->assertSame($id, $outcome['activityId']);
        $this->assertSame($outcome, $action->handle($fixture['user']->id, $fixture['target']->id, $attempt['id'], ['id' => $id, ...$input]));
        $this->assertSame([], (new ClozePlaybackReceipt)->getFillable());
        $this->expectException(ValidationException::class);
        $action->handle($fixture['user']->id, $fixture['target']->id, $attempt['id'], ['id' => $id, 'surface' => 'answer', 'playedAt' => 'tomorrow']);
    }

    private function url(string $target, string $attempt): string
    {
        return '/api/study/cloze-pilot/'.$target.'/attempts/'.$attempt.'/audio/'.strtolower((string) Str::ulid());
    }
}
