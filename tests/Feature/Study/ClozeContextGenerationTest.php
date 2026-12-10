<?php

namespace Tests\Feature\Study;

use App\Domain\Media\Models\MediaAsset;
use App\Domain\Study\ClozePilot\ClozeContextGeneration;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\GenerateClozeContextContent;
use App\Domain\Study\ClozePilot\ProcessClozeContextGeneration;
use App\Domain\Study\Exceptions\StudyPreviewMediaGenerationException;
use App\Domain\Study\Results\ClozeGeneratedContextResult;
use App\Domain\Study\Support\StudyCardGenerationDefaults;
use App\Jobs\GenerateClozeContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeContextGenerationTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_generation_is_owned_versioned_and_retry_safe_after_completion(): void
    {
        Bus::fake();
        ['target' => $target, 'production' => $card] = $this->pilot();
        $card->refresh();
        $context = ClozePilotContext::query()->where('target_id', $target->id)->firstOrFail();
        $url = $this->url($target->id, $context->id);
        $payload = ['id' => strtolower((string) Str::ulid()), 'kind' => 'reading', 'expectedVersion' => 0];
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('generation.status', 'queued');
        $this->postJson($url, $payload)->assertOk();
        $this->assertDatabaseCount('cloze_context_generations', 1);
        $this->postJson($url, [...$payload, 'id' => (string) Str::ulid()])->assertConflict();
        $this->mock(GenerateClozeContextContent::class)->shouldReceive('handle')->once()
            ->andReturn(new ClozeGeneratedContextResult(['reading' => '雨[あめ]で 試合[しあい]を 延期[えんき]しました。', 'translation' => 'We postponed the game because of rain.']));
        // A crashed worker can leave processing behind; redelivery must still finish it once.
        ClozeContextGeneration::query()->whereKey($payload['id'])->update(['status' => 'processing']);
        app(ProcessClozeContextGeneration::class)->handle($payload['id']);
        app(ProcessClozeContextGeneration::class)->handle($payload['id']);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('generation.status', 'ready');
        $this->getJson($url.'/'.$payload['id'])->assertOk()->assertJsonPath('context.editorVersion', 1);
        $this->assertSame($context->bundle, $context->fresh()->bundle);
        $this->assertSame($card->getRawOriginal(), $card->fresh()->getRawOriginal());
        $this->postJson($url, [...$payload, 'kind' => 'speech'])->assertConflict();
        $this->assertDatabaseCount('cloze_pilot_attempts', 0);
    }

    public function test_speech_defaults_to_a_pool_voice_and_keeps_it_on_request_replay(): void
    {
        Bus::fake();
        ['target' => $target] = $this->pilot();
        $context = ClozePilotContext::query()->where('target_id', $target->id)->firstOrFail();
        $context->draft = ['sentence' => '声を聞く。', 'voice_id' => null];
        $context->saveOrFail();
        $url = $this->url($target->id, $context->id);
        $payload = ['id' => strtolower((string) Str::ulid()), 'kind' => 'speech', 'expectedVersion' => 0];
        $this->postJson($url, $payload)->assertOk();
        $voice = ClozeContextGeneration::findOrFail($payload['id'])->input['voice_id'];
        $this->assertContains($voice, StudyCardGenerationDefaults::VOICE_IDS);
        $this->postJson($url, $payload)->assertOk();
        $this->assertSame($voice, ClozeContextGeneration::findOrFail($payload['id'])->input['voice_id']);
    }

    public function test_late_speech_is_discarded_after_edit(): void
    {
        Bus::fake();
        ['target' => $target, 'production' => $card, 'user' => $user] = $this->pilot();
        $context = ClozePilotContext::query()->where('target_id', $target->id)->firstOrFail();
        $url = $this->url($target->id, $context->id);
        $payload = ['id' => strtolower((string) Str::ulid()), 'kind' => 'speech', 'expectedVersion' => 0];
        $this->postJson($url, $payload)->assertOk();
        $audio = MediaAsset::factory()->for($user)->create(['disk' => 'media', 'mime_type' => 'audio/mpeg']);
        Storage::disk('media')->put($audio->path, 'generated full sentence');
        $this->mock(GenerateClozeContextContent::class)->shouldReceive('handle')->once()
            ->andReturnUsing(function () use ($context, $audio): ClozeGeneratedContextResult {
                $context->editor_version++;
                $context->draft = ['sentence' => '別の文。'];
                $context->saveOrFail();

                return new ClozeGeneratedContextResult(['audio_asset_id' => $audio->id], $audio);
            });
        app(ProcessClozeContextGeneration::class)->handle($payload['id']);
        $this->assertSame('stale', ClozeContextGeneration::query()->findOrFail($payload['id'])->status);
        $this->assertSame(['sentence' => '別の文。'], $context->fresh()->draft);
        $this->assertFalse($card->mediaAssets()->whereKey($audio->id)->exists());
        Storage::disk('media')->assertMissing($audio->path);
    }

    public function test_generation_error_can_retry_and_exhaustion_is_visible(): void
    {
        Bus::fake();
        ['target' => $target] = $this->pilot();
        $context = ClozePilotContext::query()->where('target_id', $target->id)->firstOrFail();
        $id = strtolower((string) Str::ulid());
        $this->postJson($this->url($target->id, $context->id), ['id' => $id, 'kind' => 'reading', 'expectedVersion' => 0])->assertOk();
        $this->mock(GenerateClozeContextContent::class)->shouldReceive('handle')->once()->andThrow(new \RuntimeException('provider failure'));
        try {
            app(ProcessClozeContextGeneration::class)->handle($id);
            $this->fail('Expected generation to fail.');
        } catch (\RuntimeException $error) {
            $this->assertSame('provider failure', $error->getMessage());
        }
        $this->assertSame('queued', ClozeContextGeneration::query()->findOrFail($id)->status);
        (new GenerateClozeContext($id))->failed(null);
        $this->getJson($this->url($target->id, $context->id).'/'.$id)->assertOk()->assertJsonPath('generation.status', 'failed');
    }

    public function test_foreign_generation_and_context_are_hidden(): void
    {
        Bus::fake();
        ['target' => $target, 'user' => $user] = $this->pilot();
        ['target' => $foreign] = $this->pilot();
        $context = ClozePilotContext::query()->where('target_id', $foreign->id)->firstOrFail();
        $id = strtolower((string) Str::ulid());
        $this->postJson($this->url($foreign->id, $context->id), ['id' => $id, 'kind' => 'reading', 'expectedVersion' => 0])->assertOk();
        $this->actingAs($user);
        $this->getJson($this->url($target->id, $context->id).'/'.$id)->assertNotFound();
        $this->postJson($this->url($target->id, $context->id), ['id' => $id, 'kind' => 'reading', 'expectedVersion' => 0])->assertNotFound();
    }

    private function url(string $target, string $context): string
    {
        return '/api/study/cloze-pilot/'.$target.'/contexts/'.$context.'/generations';
    }

    public function test_abandoned_requests_expire_and_stale_inputs_skip_the_provider(): void
    {
        Bus::fake();
        ['target' => $target] = $this->pilot();
        $context = ClozePilotContext::query()->where('target_id', $target->id)->firstOrFail();
        $url = $this->url($target->id, $context->id);
        $payload = ['id' => strtolower((string) Str::ulid()), 'kind' => 'speech', 'expectedVersion' => 0];
        $this->postJson($url, $payload)->assertOk();
        $this->travel(4)->hours();
        $this->getJson($url.'/'.$payload['id'])->assertOk()->assertJsonPath('generation.status', 'failed');
        $next = [...$payload, 'id' => strtolower((string) Str::ulid())];
        $this->postJson($url, $next)->assertOk();
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('generation.status', 'failed');
        $context->editor_version++;
        $context->saveOrFail();
        $this->mock(GenerateClozeContextContent::class)->shouldNotReceive('handle');
        app(ProcessClozeContextGeneration::class)->handle($next['id']);
        $this->assertSame('stale', ClozeContextGeneration::query()->findOrFail($next['id'])->status);
    }

    public function test_spend_limit_releases_without_consuming_exception_retries(): void
    {
        Bus::fake();
        ['target' => $target] = $this->pilot();
        $context = ClozePilotContext::query()->where('target_id', $target->id)->firstOrFail();
        $id = strtolower((string) Str::ulid());
        $this->postJson($this->url($target->id, $context->id), ['id' => $id, 'kind' => 'speech', 'expectedVersion' => 0])->assertOk();
        $this->mock(GenerateClozeContextContent::class)->shouldReceive('handle')->once()
            ->andThrow(StudyPreviewMediaGenerationException::spendLimitExceeded(37));
        $job = (new GenerateClozeContext($id))->withFakeQueueInteractions();
        $job->handle(app(ProcessClozeContextGeneration::class));
        $job->assertReleased(37);
        $job->assertNotFailed();
        $this->assertSame('queued', ClozeContextGeneration::query()->findOrFail($id)->status);
    }

    public function test_lost_dispatch_can_be_reenqueued_after_unique_lock_expires(): void
    {
        Queue::fake();
        $id = strtolower((string) Str::ulid());
        GenerateClozeContext::dispatch($id);
        GenerateClozeContext::dispatch($id);
        Queue::assertPushed(GenerateClozeContext::class, 1);
        $this->travel(241)->seconds();
        GenerateClozeContext::dispatch($id);
        Queue::assertPushed(GenerateClozeContext::class, 2);
    }
}
