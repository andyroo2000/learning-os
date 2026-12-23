<?php

namespace Tests\Feature\Study;

use App\Domain\Media\Models\MediaAsset;
use App\Domain\Study\ClozePilot\ClozeContextContent;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ClozeVoiceVariant;
use App\Domain\Study\ClozePilot\ProcessClozeVoiceVariant;
use App\Domain\Study\Exceptions\StudyPreviewMediaGenerationException;
use App\Domain\Study\Services\FishAudioSpeechGenerator;
use App\Domain\Study\Support\StudyCardGenerationDefaults;
use App\Domain\Study\Support\StudyMediaGenerationRateLimiter;
use App\Jobs\GenerateClozeVoiceVariant;
use App\Jobs\ProcessStudyCardDraft;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class GenerateClozeVoiceVariantTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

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
        $this->mock(FishAudioSpeechGenerator::class)->shouldReceive('generate')->once()->andReturn('voice');
        $job = (new GenerateClozeVoiceVariant($variant->id))->withFakeQueueInteractions();
        $job->handle(app(ProcessClozeVoiceVariant::class));
        $job->assertReleased(60);
        $this->assertSame(8, RateLimiter::attempts($key));
        $this->assertNull($variant->fresh()->media_asset_id);

        $this->travel(61)->seconds();
        $job->handle(app(ProcessClozeVoiceVariant::class));
        $this->assertNotNull($variant->fresh()->media_asset_id);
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
