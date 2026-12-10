<?php

namespace Tests\Feature\Study;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeOfflinePlaybackTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_offline_rotated_audio_uses_frozen_context_and_accepts_late_upload_within_original_window(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07T12:00:00.123Z'));
        $fixture = $this->pilot();
        $target = $fixture['target'];
        $base = '/api/study/cloze-pilot/'.$target->id;
        $leaseId = strtolower((string) Str::ulid());
        $lease = $this->postJson($base.'/offline/'.$leaseId)->assertOk()->json('lease');
        $context = $lease['snapshot']['contexts'][0];
        $attemptId = strtolower((string) Str::ulid());
        $event = ['id' => strtolower((string) Str::ulid()), 'attemptId' => $attemptId, 'cardId' => $fixture['production']->id,
            'contextId' => $context['id'], 'contextRevision' => $context['revision'], 'kind' => 'practice',
            'shownAt' => now()->toJSON(), 'revealedAt' => now()->toJSON(), 'timeZone' => $target->time_zone];
        $this->postJson($base.'/offline/'.$leaseId.'/events', $event)->assertOk();
        $url = $base.'/attempts/'.$attemptId.'/audio/'.strtolower((string) Str::ulid());
        $this->postJson($url, ['surface' => 'answer', 'playedAt' => now()->subMillisecond()->toJSON()])
            ->assertConflict()->assertJsonPath('reason', 'playback_outside_review');
        $playedAt = now()->addSeconds(2)->toJSON();
        $this->travelTo(Carbon::parse($lease['expiresAt'])->addDay());
        $input = ['surface' => 'answer', 'playedAt' => $playedAt];
        $response = $this->postJson($url, $input)->assertOk()->json();
        $this->postJson($url, $input)->assertExactJson($response);
        $lateUrl = $base.'/attempts/'.$attemptId.'/audio/'.strtolower((string) Str::ulid());
        $this->postJson($lateUrl, ['surface' => 'answer', 'playedAt' => now()->toJSON()])->assertConflict();
        $event = DB::table('cloze_exposure_events')->where('kind', 'answer_audio')->sole();
        $this->assertSame($context['id'], $event->context_id);
        $this->assertSame($attemptId, $event->attempt_id);
        $this->assertSame($playedAt, Carbon::parse($event->occurred_at, 'UTC')->toJSON());
        $this->assertDatabaseCount('card_review_events', 0);
        DB::table('cloze_offline_leases')->where('id', $leaseId)->delete();
        $this->postJson($lateUrl, $input)->assertConflict()->assertJsonPath('reason', 'playback_expired');
        $this->postJson($url, $input)->assertExactJson($response);
    }

    public function test_prompt_audio_is_allowed_only_when_it_exists_on_the_frozen_prompt(): void
    {
        $fixture = $this->pilot();
        $this->travelTo(Carbon::parse('2026-12-07T12:00:00.123Z'));
        $card = $fixture['recognition'];
        $reference = ['url' => '/api/media/audio.mp3', 'source' => 'imported'];
        $card->prompt_json = ['type' => 'audio', 'cueAudio' => $reference];
        $card->saveOrFail();
        $base = '/api/study/cloze-pilot/'.$fixture['target']->id;
        $id = strtolower((string) Str::ulid());
        $this->postJson($base.'/activities/'.$id, ['kind' => 'practice', 'cardId' => $card->id])->assertOk();
        $url = $base.'/attempts/'.$id.'/audio/'.strtolower((string) Str::ulid());
        $this->postJson($url, ['surface' => 'prompt', 'playedAt' => now()->subMilliseconds(43)->toJSON()])->assertOk();
        $this->assertDatabaseHas('cloze_exposure_events', ['kind' => 'prompt_audio', 'occurred_at' => now()->format('Y-m-d H:i:s.v')]);
        $this->assertDatabaseCount('card_review_events', 0);
    }
}
