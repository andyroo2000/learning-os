<?php

namespace Tests\Feature\Study;

use App\Domain\Study\ClozePilot\BeginClozeActivity;
use App\Domain\Study\ClozePilot\ClozePilotAccess;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeTimedActivityTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_actual_time_and_canonical_retry_preserve_the_original_separation(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07T12:00:00.123Z'));
        ['target' => $target] = $this->pilot();
        $id = strtolower((string) Str::ulid());
        $url = $this->url($target->id, $id);
        $input = ['kind' => 'audio', 'occurredAt' => '2026-12-07T06:00:00.123-05:00'];
        $this->postJson($url, $input)->assertOk()->assertJsonPath('activityId', $id);
        $attempt = ClozePilotAttempt::findOrFail($id);
        $this->assertSame('2026-12-07T11:00:00.123000Z', $attempt->shown_at->toJSON());
        $this->assertSame('2026-12-08T11:00:00.123000Z', $attempt->separation_until->toJSON());
        $ledger = DB::table('cloze_exposure_events')->get();
        $this->travel(6)->days();
        $this->postJson($url, [...$input, 'occurredAt' => '2026-12-07T11:00:00.123Z'])->assertOk();
        $this->assertEquals($ledger, DB::table('cloze_exposure_events')->get());
        $this->postJson($url, [...$input, 'occurredAt' => now()->toJSON()])->assertConflict();
        $this->actingAs(User::factory()->create());
        $this->postJson($url, $input)->assertNotFound();
    }

    public function test_late_preview_demotes_a_previously_accepted_primed_review(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07T12:00:00.123Z'));
        ['target' => $target] = $this->pilot();
        $seen = now()->toJSON();
        $this->travel(1)->minutes();
        $attempt = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'good')->assertOk();
        $this->assertDatabaseCount('card_review_events', 1);
        $this->postJson($this->url($target->id), ['kind' => 'preview', 'occurredAt' => $seen])->assertOk();
        $this->assertDatabaseMissing('card_review_events', ['id' => $attempt['id']]);
        $this->assertSame('practice', ClozePilotAttempt::findOrFail($attempt['id'])->status);
    }

    public function test_invalid_or_outdated_times_and_backdated_practice_write_nothing(): void
    {
        ['target' => $target] = $this->pilot();
        foreach ([null, 123, 'tomorrow', '2026-12-07T12:00:00', []] as $invalid) {
            $this->postJson($this->url($target->id), ['kind' => 'audio', 'occurredAt' => $invalid])->assertUnprocessable();
        }
        foreach ([now()->subDays(5)->subSecond(), now()->addSeconds(31)] as $at) {
            $this->postJson($this->url($target->id), ['kind' => 'audio', 'occurredAt' => $at->toJSON()])->assertConflict();
        }
        $this->postJson($this->url($target->id), ['kind' => 'practice', 'occurredAt' => now()->toJSON()])->assertUnprocessable();
        $this->assertDatabaseCount('cloze_exposure_events', 0);
        $this->assertDatabaseCount('cloze_pilot_attempts', 0);
    }

    public function test_direct_action_normalizes_ids_and_enforces_timestamp_validation(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $id = strtoupper((string) Str::ulid());
        $attempt = app(ClozePilotAccess::class)->locked($target->user_id, $target->id,
            fn ($locked) => app(BeginClozeActivity::class)->handle($locked, $id,
                ['kind' => 'audio', 'cardId' => ' '.strtoupper($card->id).' ', 'occurredAt' => now()->toJSON()]));
        $this->assertSame(strtolower($id), $attempt->id);
        $this->assertSame($card->id, $attempt->card_id);
        $this->expectException(ValidationException::class);
        app(BeginClozeActivity::class)->handle($target, $id, ['kind' => 'audio', 'occurredAt' => 'tomorrow']);
    }

    private function url(string $target, ?string $id = null): string
    {
        return '/api/study/cloze-pilot/'.$target.'/activities/'.($id ?? Str::ulid());
    }
}
