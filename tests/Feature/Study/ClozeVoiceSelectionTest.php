<?php

namespace Tests\Feature\Study;

use App\Domain\Media\Models\MediaAsset;
use App\Domain\Study\ClozePilot\ClozeContextContent;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ClozeVoiceVariant;
use App\Domain\Study\Support\StudyCardGenerationDefaults;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeVoiceSelectionTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_new_attempt_switches_voice_after_a_lapse_but_resume_uses_the_frozen_recording(): void
    {
        ['target' => $target, 'production' => $card, 'user' => $user, 'contexts' => [$context]] = $this->examples();
        $first = $this->beginPilot($target->id);
        $this->assertSame($context->bundle['answer']['answerAudio'], $first['card']['answer']['answerAudio']);
        $alternate = $this->variant($context, 1, $this->audio($user));
        $this->assertSame($first['card'], $this->beginPilot($target->id)['card']);
        $this->actOnPilot($target->id, $first['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $first['id'], 'again')->assertOk();
        $this->travelTo($card->fresh()->due_at->addSecond());

        $next = $this->beginPilot($target->id);
        $this->assertSame($first['contextId'], $next['contextId']);
        $this->assertSame($alternate->voice_id, $next['card']['answer']['answerAudioVoiceId']);
        $audio = $next['card']['presentation']['answer']['audio'];
        $this->assertSame($next['card']['answer']['answerAudio'], $audio);
        $this->assertSame($alternate->media_asset_id, $audio['id']);
        $this->assertSame('new voice', $this->getJson($audio['url'])->assertOk()->streamedContent());
        $this->variant($context, 2, $this->audio($user));
        $this->assertSame($next['card'], $this->beginPilot($target->id)['card']);
        $this->assertSame($context->bundle, $context->fresh()->bundle);
        $this->assertDatabaseCount('card_review_events', 1);
        $this->travelBack();
    }

    public function test_practice_skips_the_previous_example_and_sibling_speakers_when_both_are_known(): void
    {
        ['target' => $target, 'user' => $user, 'contexts' => [$one, $two]] = $this->examples();
        $first = $this->practice($one);
        $this->variant($two, 1, $this->audio($user));
        $second = $this->practice($two);
        $this->assertNotSame($first, $second);
        $this->variant($one, 1, $this->audio($user));
        $third = $this->variant($one, 2, $this->audio($user));
        $this->assertSame($third->voice_id, $this->practice($one));
        $this->assertDatabaseCount('card_review_events', 0);
        $this->assertNull($target->fresh()->last_context_id);
    }

    public function test_a_sibling_last_reviewed_before_voice_tracking_still_prevents_a_repeat(): void
    {
        ['user' => $user, 'contexts' => [$one, $two]] = $this->examples();
        $this->practice($one);
        $attempt = ClozePilotAttempt::sole();
        $snapshot = $attempt->card_snapshot;
        unset($snapshot['answer']['answerAudioVoiceId']);
        $attempt->card_snapshot = $snapshot;
        $attempt->saveOrFail();
        $next = $this->variant($two, 1, $this->audio($user));
        $this->assertSame($next->voice_id, $this->practice($two));
        $this->travelBack();
    }

    public function test_offline_lease_freezes_one_recording_per_example_and_selects_again_after_synced_use(): void
    {
        ['target' => $target, 'user' => $user, 'contexts' => $contexts] = $this->examples();
        foreach ($contexts as $context) {
            $this->variant($context, 1, $this->audio($user));
            $this->variant($context, 2, $this->audio($user));
        }
        $route = '/api/study/cloze-pilot/'.$target->id.'/offline/';
        $url = $route.Str::ulid();
        DB::enableQueryLog();
        try {
            $lease = $this->postJson($url)->assertOk()->json('lease');
            $reads = collect(DB::getQueryLog())->filter(fn (array $row): bool => str_contains($row['query'], 'cloze_voice_variants'));
            $this->assertCount(1, $reads);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $prepared = $lease['snapshot']['contexts'];
        $this->assertCount(3, collect($prepared)->pluck('bundle.answer.answerAudioVoiceId')->unique());
        $this->assertDatabaseCount('cloze_pilot_attempts', 0);
        $this->travel(1)->seconds();
        $input = ['id' => (string) Str::ulid(), 'attemptId' => strtolower((string) Str::ulid()), 'cardId' => $target->production_card_id,
            'kind' => 'practice', 'contextId' => $prepared[0]['id'], 'contextRevision' => $prepared[0]['revision'],
            'shownAt' => now()->toJSON(), 'timeZone' => $target->time_zone];
        $this->postJson($url.'/events', $input)->assertOk();
        $attempt = ClozePilotAttempt::findOrFail($input['attemptId']);
        $this->assertSame($prepared[0]['bundle']['answer'], $attempt->card_snapshot['answer']);
        $this->assertSame($lease, $this->postJson($url)->assertOk()->json('lease'));
        $next = $this->postJson($route.Str::ulid())->assertOk()->json('lease.snapshot.contexts.0.bundle.answer');
        $this->assertNotSame($attempt->card_snapshot['answer']['answerAudioVoiceId'], $next['answerAudioVoiceId']);
        $this->travelBack();
    }

    public function test_pending_obsolete_foreign_and_imported_tracks_cannot_replace_the_published_recording(): void
    {
        ['target' => $target, 'user' => $user, 'contexts' => [$one, $two]] = $this->examples();
        $this->variant($one, 1, null);
        $this->variant($one, 2, $this->audio(User::factory()->create()));
        $obsolete = $this->variant($one, 3, $this->audio($user));
        $obsolete->base_audio_id = $two->published_content['audio_asset_id'];
        $obsolete->saveOrFail();
        $this->variant($two, 1, $this->audio($user));
        $two->published_content = [...$two->published_content, 'audio_source' => 'imported'];
        $two->saveOrFail();
        $this->practice($one);
        $prepared = $this->postJson('/api/study/cloze-pilot/'.$target->id.'/offline/'.Str::ulid())
            ->assertOk()->json('lease.snapshot.contexts');
        $this->assertSame($one->bundle['answer']['answerAudio'], $prepared[0]['bundle']['answer']['answerAudio']);
        $this->assertSame($two->bundle, $prepared[1]['bundle']);
    }

    private function examples(): array
    {
        $this->travelTo(now()->setTimezone('America/New_York')->startOfDay()->addHours(10)->utc());
        $fixture = $this->pilot();
        $contexts = ClozePilotContext::query()->orderBy('id')->get();
        foreach ($contexts as $context) {
            $context->published_content = [...ClozeContextContent::published($context),
                'audio_source' => 'generated', 'voice_id' => StudyCardGenerationDefaults::VOICE_IDS[0]];
            $context->saveOrFail();
        }
        $fixture['target']->forceFill(['remaining_context_ids' => $contexts->modelKeys()])->saveOrFail();

        return [...$fixture, 'contexts' => $contexts->all()];
    }

    private function audio(User $user): MediaAsset
    {
        $asset = MediaAsset::factory()->for($user)->create(['mime_type' => 'audio/mpeg', 'original_filename' => 'alternate.mp3']);
        Storage::disk('media')->put($asset->path, 'new voice');

        return $asset;
    }

    private function variant(ClozePilotContext $context, int $index, ?MediaAsset $audio): ClozeVoiceVariant
    {
        $variant = new ClozeVoiceVariant;
        $variant->context_id = $context->id;
        $variant->base_audio_id = $context->published_content['audio_asset_id'];
        $variant->voice_id = StudyCardGenerationDefaults::VOICE_IDS[$index];
        $variant->media_asset_id = $audio?->id;
        $variant->saveOrFail();

        return $variant;
    }

    private function practice(ClozePilotContext $context): string
    {
        $this->travel(1)->seconds();
        $url = '/api/study/cloze-pilot/'.$context->target_id.'/activities/'.Str::ulid();

        return $this->postJson($url, ['contextId' => $context->id, 'kind' => 'practice'])
            ->assertOk()->json('attempt.card.answer.answerAudioVoiceId');
    }
}
