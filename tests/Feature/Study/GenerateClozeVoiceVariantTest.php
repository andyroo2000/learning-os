<?php

namespace Tests\Feature\Study;

use App\Domain\Media\Models\MediaAsset;
use App\Domain\Study\ClozePilot\ClozeContextContent;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozePilot\ClozeVoiceRecording;
use App\Domain\Study\ClozePilot\ClozeVoiceVariant;
use App\Domain\Study\ClozePilot\ProcessClozeVoiceVariant;
use App\Domain\Study\Exceptions\StudyPreviewMediaGenerationException;
use App\Domain\Study\Services\FishAudioSpeechGenerator;
use App\Domain\Study\Support\StudyCardGenerationDefaults;
use App\Domain\Study\Support\StudyMediaGenerationRateLimiter;
use App\Jobs\DiscardClozeVoiceRecording;
use App\Jobs\GenerateClozeVoiceVariant;
use App\Jobs\ProcessStudyCardDraft;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class GenerateClozeVoiceVariantTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_retry_recovers_the_paid_asset_even_when_the_background_allowance_is_exhausted(): void
    {
        [$variant, , $card] = $this->fixture();
        $key = app(StudyMediaGenerationRateLimiter::class)->keyFor($card->deck->user_id);
        RateLimiter::increment($key, 60, 7);
        $this->mock(FishAudioSpeechGenerator::class)->shouldReceive('generate')->once()->andReturn('paid audio');
        $asset = $this->interruptAttachment($variant);
        $this->assertSame(8, RateLimiter::attempts($key));
        $count = MediaAsset::query()->count();

        (new GenerateClozeVoiceVariant($variant->id))->handle(app(ProcessClozeVoiceVariant::class));

        $this->assertSame($asset->id, $variant->fresh()->media_asset_id);
        $this->assertSame('paid audio', Storage::disk('media')->get($asset->path));
        $this->assertDatabaseHas('card_media', ['card_id' => $card->id, 'media_asset_id' => $asset->id]);
        $this->assertDatabaseCount('media_assets', $count);
        $this->assertSame(8, RateLimiter::attempts($key));
    }

    public function test_retry_recovers_the_file_if_interrupted_before_the_media_row_was_created(): void
    {
        [$variant] = $this->fixture();
        $this->mock(FishAudioSpeechGenerator::class)->shouldReceive('generate')->once()->andReturn('audio');
        $this->failOnceOn('eloquent.creating: '.MediaAsset::class);
        $this->assertInterrupted($variant);
        $files = Storage::disk('media')->allFiles('study/generated');
        $this->assertCount(1, $files);
        $this->assertDatabaseMissing('media_assets', ['path' => $files[0]]);

        app(ProcessClozeVoiceVariant::class)->handle($variant->id);

        $this->assertDatabaseHas('media_assets', ['path' => $files[0], 'id' => $variant->fresh()->media_asset_id]);
    }

    public function test_retry_does_not_attach_damaged_audio_or_bill_for_a_replacement(): void
    {
        [$variant] = $this->fixture();
        $this->mock(FishAudioSpeechGenerator::class)->shouldReceive('generate')->once()->andReturn('audio');
        $asset = $this->interruptAttachment($variant);
        Storage::disk('media')->put($asset->path, 'wrong');

        $this->assertThrows(fn () => app(ProcessClozeVoiceVariant::class)->handle($variant->id),
            StudyPreviewMediaGenerationException::class);
        $this->assertNull($variant->fresh()->media_asset_id);
    }

    public function test_receipt_conflict_does_not_overwrite_another_workers_recording(): void
    {
        [$variant] = $this->fixture();
        $key = 'cloze-voice:recording:'.$variant->id;
        $this->mock(FishAudioSpeechGenerator::class)->shouldReceive('generate')->once()
            ->andReturnUsing(function () use ($key): string {
                Cache::put($key, ['id' => 'competing recording'], 60);

                return 'late speech';
            });
        $this->assertThrows(fn () => app(ProcessClozeVoiceVariant::class)->handle($variant->id),
            StudyPreviewMediaGenerationException::class);

        $this->assertSame(['id' => 'competing recording'], Cache::get($key));
        $this->assertNull($variant->fresh()->media_asset_id);
        $this->assertSame([], Storage::disk('media')->allFiles('study/generated'));
    }

    public function test_retry_discards_obsolete_speech_after_the_source_becomes_imported(): void
    {
        [$variant, $context] = $this->fixture();
        $this->mock(FishAudioSpeechGenerator::class)->shouldReceive('generate')->once()->andReturn('audio');
        $asset = $this->interruptAttachment($variant);
        $context->published_content = [...$context->published_content, 'audio_source' => 'imported'];
        $context->saveOrFail();

        app(ProcessClozeVoiceVariant::class)->handle($variant->id);

        $this->assertNull($variant->fresh()->media_asset_id);
        $this->assertDatabaseMissing('media_assets', ['id' => $asset->id]);
        $this->assertDatabaseHas('media_assets', ['id' => $variant->base_audio_id]);
        Storage::disk('media')->assertMissing($asset->path);
    }

    public function test_exhausted_job_retries_cleanup_after_a_crashed_workers_lock_expires(): void
    {
        $this->freezeTime();
        Queue::fake();
        [$variant] = $this->fixture();
        $this->mock(FishAudioSpeechGenerator::class)->shouldReceive('generate')->once()->andReturn('audio');
        $asset = $this->interruptAttachment($variant);
        $job = new GenerateClozeVoiceVariant($variant->id);
        $guard = $job->middleware()[0];

        $this->assertTrue(Cache::lock($guard->getLockKey($job), 240)->get());
        $job->failed(null);
        Queue::assertPushed(DiscardClozeVoiceRecording::class, 1);
        $cleanup = Queue::pushed(DiscardClozeVoiceRecording::class)->sole()->withFakeQueueInteractions();
        $this->assertSame($asset->id, $cleanup->mediaId);
        $run = fn () => $cleanup->handle(app(ClozeVoiceRecording::class));
        $cleanup->middleware()[0]->handle($cleanup, $run);
        $cleanup->assertReleased(10);
        Storage::disk('media')->assertExists($asset->path);

        $this->travel(241)->seconds();
        $cleanup->middleware()[0]->handle($cleanup, $run);

        Storage::disk('media')->assertMissing($asset->path);
        $this->assertDatabaseMissing('media_assets', ['id' => $asset->id]);
    }

    public function test_delayed_cleanup_cannot_remove_the_replacement_workers_pending_audio(): void
    {
        [$variant] = $this->fixture();
        $this->mock(FishAudioSpeechGenerator::class)->shouldReceive('generate')->once()->andReturn('replacement');
        $asset = $this->interruptAttachment($variant);
        $old = new DiscardClozeVoiceRecording($variant->id, strtolower((string) Str::ulid()));
        $old->handle(app(ClozeVoiceRecording::class));
        app(ProcessClozeVoiceVariant::class)->handle($variant->id);

        Storage::disk('media')->assertExists($asset->path);
        $this->assertSame($asset->id, $variant->fresh()->media_asset_id);
    }

    public function test_terminal_cleanup_preserves_an_already_attached_recording(): void
    {
        [$variant, , $card] = $this->fixture();
        $this->mock(FishAudioSpeechGenerator::class)->shouldReceive('generate')->once()->andReturn('audio');
        $asset = $this->interruptAttachment($variant);
        $card->mediaAssets()->syncWithoutDetaching([$asset->id]);
        $variant->media_asset_id = $asset->id;
        $variant->saveOrFail();

        (new GenerateClozeVoiceVariant($variant->id))->failed(null);

        Storage::disk('media')->assertExists($asset->path);
        $this->assertSame($asset->id, $variant->fresh()->media_asset_id);
        $this->assertDatabaseHas('card_media', ['card_id' => $card->id, 'media_asset_id' => $asset->id]);
    }

    public function test_retry_replaces_the_recording_if_the_spoken_text_changed(): void
    {
        [$variant, $context] = $this->fixture();
        $this->mock(FishAudioSpeechGenerator::class)->shouldReceive('generate')->twice()->andReturn('old', 'new');
        $asset = $this->interruptAttachment($variant);
        $context->published_content = [...$context->published_content, 'pronunciation' => 'よみかた'];
        $context->saveOrFail();

        app(ProcessClozeVoiceVariant::class)->handle($variant->id);

        Storage::disk('media')->assertMissing($asset->path);
        $new = MediaAsset::query()->findOrFail($variant->fresh()->media_asset_id);
        $this->assertSame('new', Storage::disk('media')->get($new->path));
    }

    private function interruptAttachment(ClozeVoiceVariant $variant): MediaAsset
    {
        $saved = false;
        Event::listen('eloquent.created: '.MediaAsset::class, function () use (&$saved): void {
            if (! $saved) {
                $saved = true;
                $this->failOnceOn('eloquent.retrieved: '.ClozePilotTarget::class);
            }
        });
        $this->assertInterrupted($variant);

        return MediaAsset::query()->where('path', 'like', 'study/generated/%')->sole();
    }

    private function failOnceOn(string $event): void
    {
        $pending = true;
        Event::listen($event, function () use (&$pending): void {
            if ($pending) {
                $pending = false;
                throw new RuntimeException('Interrupted worker');
            }
        });
    }

    private function assertInterrupted(ClozeVoiceVariant $variant): void
    {
        $this->assertThrows(fn () => app(ProcessClozeVoiceVariant::class)->handle($variant->id),
            RuntimeException::class, 'Interrupted worker');
        $this->assertNull($variant->fresh()->media_asset_id);
    }

    public function test_redelivery_attaches_one_recording_without_changing_the_published_card_or_draft(): void
    {
        [$variant, $context, $card] = $this->fixture();
        $context->draft = ['sentence' => '未公開です。'];
        $context->saveOrFail();
        $published = $context->getRawOriginal();
        $original = $card->getRawOriginal();
        $this->mock(FishAudioSpeechGenerator::class)->shouldReceive('generate')->once()
            ->with($context->published_content['sentence'], $variant->voice_id)->andReturn('second voice');

        $job = new GenerateClozeVoiceVariant(strtoupper($variant->id));
        $this->assertSame(ProcessStudyCardDraft::QUEUE_NAME, $job->queue);
        $this->assertSame($variant->id, $job->uniqueId());
        $job->handle(app(ProcessClozeVoiceVariant::class));
        $job->handle(app(ProcessClozeVoiceVariant::class));

        $audio = MediaAsset::query()->findOrFail($variant->fresh()->media_asset_id);
        $this->assertSame('second voice', Storage::disk($audio->disk)->get($audio->path));
        $this->assertDatabaseHas('card_media', ['card_id' => $card->id, 'media_asset_id' => $audio->id]);
        $this->assertDatabaseHas('card_media', ['card_id' => $card->id, 'media_asset_id' => $variant->base_audio_id]);
        $this->assertSame($published, $context->fresh()->getRawOriginal());
        $this->assertSame($original, $card->fresh()->getRawOriginal());
        $this->assertDatabaseCount('cloze_pilot_attempts', 0);
    }

    public function test_replacement_during_generation_discards_the_obsolete_recording(): void
    {
        [$variant, $context] = $this->fixture();
        $context->published_content = [...$context->published_content, 'pronunciation' => ' あめでしあいをえんきしました。 '];
        $context->saveOrFail();
        $this->mock(FishAudioSpeechGenerator::class)->shouldReceive('generate')->once()
            ->with('あめでしあいをえんきしました。', $variant->voice_id)
            ->andReturnUsing(function () use ($context): string {
                $context->published_content = [...$context->published_content, 'audio_asset_id' => strtolower((string) Str::ulid())];
                $context->saveOrFail();

                return 'obsolete speech';
            });
        $count = MediaAsset::query()->count();

        app(ProcessClozeVoiceVariant::class)->handle($variant->id);

        $this->assertNull($variant->fresh()->media_asset_id);
        $this->assertDatabaseCount('media_assets', $count);
        $this->assertSame([], Storage::disk('media')->allFiles('study/generated'));
    }

    public function test_a_late_worker_discards_only_its_own_result_after_another_worker_finishes(): void
    {
        [$variant, , $card] = $this->fixture();
        $first = MediaAsset::factory()->for($card->deck->user)->create(['disk' => 'media', 'mime_type' => 'audio/mpeg']);
        Storage::disk('media')->put($first->path, 'first result');
        $this->mock(FishAudioSpeechGenerator::class)->shouldReceive('generate')->once()
            ->andReturnUsing(function () use ($variant, $card, $first): string {
                $card->mediaAssets()->syncWithoutDetaching([$first->id]);
                $variant->media_asset_id = $first->id;
                $variant->saveOrFail();

                return 'late result';
            });
        $count = MediaAsset::query()->count();

        app(ProcessClozeVoiceVariant::class)->handle($variant->id);

        $this->assertSame($first->id, $variant->fresh()->media_asset_id);
        $this->assertDatabaseHas('card_media', ['card_id' => $card->id, 'media_asset_id' => $first->id]);
        $this->assertDatabaseCount('media_assets', $count);
        Storage::disk('media')->assertExists($first->path);
        $this->assertSame([], Storage::disk('media')->allFiles('study/generated'));
    }

    public function test_missing_disabled_and_imported_sources_never_spend_generation_quota(): void
    {
        [$variant, $context] = $this->fixture();
        $this->mock(FishAudioSpeechGenerator::class)->shouldNotReceive('generate');
        $worker = app(ProcessClozeVoiceVariant::class);
        $worker->handle(strtolower((string) Str::ulid()));
        $context->disabled_at = now();
        $context->saveOrFail();
        $worker->handle($variant->id);

        $context->disabled_at = null;
        $context->published_content = [...$context->published_content, 'audio_source' => 'imported'];
        $context->saveOrFail();
        $worker->handle($variant->id);
        $this->assertNull($variant->fresh()->media_asset_id);
    }

    public function test_duplicate_voice_and_detached_base_audio_are_skipped(): void
    {
        [$variant, $context, $card] = $this->fixture();
        $this->mock(FishAudioSpeechGenerator::class)->shouldNotReceive('generate');
        $worker = app(ProcessClozeVoiceVariant::class);
        $variant->voice_id = $context->published_content['voice_id'];
        $variant->saveOrFail();
        $worker->handle($variant->id);
        $variant->voice_id = StudyCardGenerationDefaults::VOICE_IDS[1];
        $variant->saveOrFail();
        $card->mediaAssets()->detach($variant->base_audio_id);
        $worker->handle($variant->id);
        $this->assertNull($variant->fresh()->media_asset_id);
    }

    public function test_background_work_reserves_interactive_capacity_and_resumes_after_reset(): void
    {
        $this->freezeTime();
        [$variant, , $card] = $this->fixture();
        $limit = app(StudyMediaGenerationRateLimiter::class);
        $key = $limit->keyFor($card->deck->user_id);
        RateLimiter::increment($key, 60, 8);
        $this->travel(17)->seconds();
        $this->mock(FishAudioSpeechGenerator::class)->shouldReceive('generate')->once()->andReturn('voice');
        $job = (new GenerateClozeVoiceVariant($variant->id))->withFakeQueueInteractions();
        $job->handle(app(ProcessClozeVoiceVariant::class));
        $job->assertReleased(43);
        $this->assertSame(8, RateLimiter::attempts($key));
        $this->assertNull($variant->fresh()->media_asset_id);

        $limit->consume($card->deck->user_id);
        $limit->consume($card->deck->user_id);
        $this->assertSame(10, RateLimiter::attempts($key));
        $this->travel(44)->seconds();
        $job->handle(app(ProcessClozeVoiceVariant::class));
        $this->assertNotNull($variant->fresh()->media_asset_id);
    }

    public function test_an_in_progress_reservation_delays_only_the_same_owner_without_spending(): void
    {
        [$variant, , $card] = $this->fixture();
        $limiter = app(StudyMediaGenerationRateLimiter::class);
        $owner = $card->deck->user_id;
        $key = $limiter->keyFor($owner);
        $this->mock(FishAudioSpeechGenerator::class)->shouldNotReceive('generate');
        $job = (new GenerateClozeVoiceVariant($variant->id))->withFakeQueueInteractions();

        Cache::lock($key.':reservation', 10)->get(function () use ($job, $limiter, $owner): void {
            $limiter->consume($owner + 1);
            $job->handle(app(ProcessClozeVoiceVariant::class));
        });

        $job->assertReleased(1);
        $this->assertSame(0, RateLimiter::attempts($key));
        $this->assertSame(1, RateLimiter::attempts($limiter->keyFor($owner + 1)));
    }

    public function test_provider_throttling_releases_the_job_without_publishing(): void
    {
        [$variant] = $this->fixture();
        $this->mock(FishAudioSpeechGenerator::class)->shouldReceive('generate')->once()
            ->andThrow(StudyPreviewMediaGenerationException::providerRateLimited('Fish Audio'));
        $job = (new GenerateClozeVoiceVariant($variant->id))->withFakeQueueInteractions();

        $job->handle(app(ProcessClozeVoiceVariant::class));

        $job->assertReleased(60);
        $job->assertNotFailed();
        $this->assertNull($variant->fresh()->media_asset_id);
    }

    private function fixture(): array
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $context = ClozePilotContext::query()->where('target_id', $target->id)->firstOrFail();
        $context->published_content = [
            ...ClozeContextContent::published($context),
            'audio_source' => 'generated', 'voice_id' => StudyCardGenerationDefaults::VOICE_IDS[0],
        ];
        $context->saveOrFail();
        $variant = new ClozeVoiceVariant;
        $variant->context_id = $context->id;
        $variant->base_audio_id = $context->published_content['audio_asset_id'];
        $variant->voice_id = StudyCardGenerationDefaults::VOICE_IDS[1];
        $variant->saveOrFail();

        return [$variant, $context, $card->fresh()];
    }
}
