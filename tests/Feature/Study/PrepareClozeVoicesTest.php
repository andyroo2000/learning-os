<?php

namespace Tests\Feature\Study;

use App\Domain\Study\ClozePilot\ClozeContextContent;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ClozeVoiceVariant;
use App\Domain\Study\ClozePilot\ProcessClozeContextGeneration;
use App\Domain\Study\Services\FishAudioSpeechGenerator;
use App\Domain\Study\Support\StudyCardGenerationDefaults;
use App\Jobs\GenerateClozeVoiceVariant;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class PrepareClozeVoicesTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_random_generation_prepares_every_other_speaker_once_on_publication(): void
    {
        [$context, $url] = $this->example();
        $this->generate($url, 0);
        $base = $context->fresh()->draft;
        $this->assertDatabaseCount('cloze_voice_variants', 0);
        $published = $this->publish($url, 1);
        $this->assertNull($published['voice_id']);
        $this->assertArrayNotHasKey('random_voice', $published);
        $this->assertSame($base['audio_asset_id'], $published['audio_asset_id']);
        $variants = ClozeVoiceVariant::all();
        $this->assertEqualsCanonicalizing(StudyCardGenerationDefaults::VOICE_IDS, [
            $base['voice_id'], ...$variants->pluck('voice_id'),
        ]);
        $this->assertSame([$base['audio_asset_id']], $variants->pluck('base_audio_id')->unique()->all());
        $this->assertSame([$context->id], $variants->pluck('context_id')->unique()->all());
        $this->getJson(dirname($url))->assertOk()->assertJsonPath('contexts.0.published.voice_id', null);

        $this->save($url, 2, [...$published, 'translation' => 'The game was postponed.']);
        $this->assertSame($published['audio_asset_id'], $this->publish($url, 3)['audio_asset_id']);
        Bus::assertDispatchedTimes(GenerateClozeVoiceVariant::class, count(StudyCardGenerationDefaults::VOICE_IDS) - 1);
        $pinned = $this->save($url, 4, [...$published, 'voice_id' => $base['voice_id']]);
        $this->assertNull($pinned['audio_asset_id']);
        $this->assertNull($pinned['audio_text']);
    }

    public function test_saving_variable_speech_after_reveal_keeps_the_original_review_gradable(): void
    {
        Bus::fake();
        ['target' => $target] = $this->pilot();
        $attempt = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $url = '/api/study/cloze-pilot/'.$target->id.'/contexts/'.$attempt['contextId'];
        $this->generate($url, 0);
        $this->publish($url, 1);
        $this->assertDatabaseCount('card_review_events', 0);
        $resumed = $this->beginPilot($target->id);
        $this->assertSame($attempt['id'], $resumed['id']);
        $this->assertSame($attempt['card'], $resumed['card']);
        $this->actOnPilot($target->id, $attempt['id'], 'good')->assertOk()
            ->assertJsonPath('attempt.status', 'graded')->assertJsonPath('attempt.practice', false);
        $this->assertDatabaseHas('card_review_events', ['id' => $attempt['id']]);
    }

    public function test_selecting_a_specific_voice_does_not_request_alternates_even_with_forged_input(): void
    {
        [$context, $url] = $this->example();
        $voice = StudyCardGenerationDefaults::VOICE_IDS[0];
        $this->save($url, 0, [...ClozeContextContent::published($context), 'voice_id' => $voice]);
        $this->generate($url, 1);
        $this->save($url, 2, [...$context->fresh()->draft, 'random_voice' => true]);
        $this->assertSame($voice, $this->publish($url, 3)['voice_id']);
        Bus::assertNotDispatched(GenerateClozeVoiceVariant::class);
        $this->assertDatabaseCount('cloze_voice_variants', 0);
    }

    public function test_a_recording_without_a_voice_does_not_opt_in_on_translation_edits(): void
    {
        [$context, $url] = $this->example();
        $original = ClozeContextContent::published($context);
        $this->save($url, 0, [...$original, 'translation' => 'Rescheduled.', 'random_voice' => true]);
        $published = $this->publish($url, 1);
        $this->assertSame($original['audio_asset_id'], $published['audio_asset_id']);
        Bus::assertNotDispatched(GenerateClozeVoiceVariant::class);
        $this->assertDatabaseCount('cloze_voice_variants', 0);
    }

    public function test_a_random_draft_survives_a_translation_change_but_not_new_spoken_text(): void
    {
        [$context, $url] = $this->example();
        $this->generate($url, 0);
        $draft = $this->getJson(dirname($url))->assertOk()->json('contexts.0.draft');
        $this->assertNull($draft['voice_id']);
        $saved = $this->save($url, 1, [...$draft, 'translation' => 'Another translation.']);
        $this->assertNull($saved['voice_id']);
        $this->assertSame($draft['audio_asset_id'], $saved['audio_asset_id']);
        $this->assertTrue($context->fresh()->draft['random_voice']);
        $edited = $this->save($url, 2, [...$saved, 'pronunciation' => 'しあい']);
        $this->assertNull($edited['audio_asset_id']);
        $this->assertArrayNotHasKey('random_voice', $context->fresh()->draft);
        Bus::assertNotDispatched(GenerateClozeVoiceVariant::class);
    }

    public function test_reenabling_resumes_only_unfinished_voices_for_the_same_recording(): void
    {
        [, $url] = $this->example();
        $this->generate($url, 0);
        $this->publish($url, 1);
        $this->putJson($url, ['action' => 'disable', 'expectedVersion' => 2])->assertOk();
        $missing = ClozeVoiceVariant::query()->firstOrFail();
        ClozeVoiceVariant::query()->where('id', '!=', $missing->id)->update(['media_asset_id' => $missing->base_audio_id]);
        // A worker that skipped this disabled example has finished and released its lock.
        app(UniqueLock::class)->release(new GenerateClozeVoiceVariant($missing->id));
        Bus::fake();
        $this->putJson($url, ['action' => 'enable', 'expectedVersion' => 3])->assertOk();
        Bus::assertDispatchedTimes(GenerateClozeVoiceVariant::class, 1);
        Bus::assertDispatched(GenerateClozeVoiceVariant::class, fn ($job) => $job->variantId === $missing->id);
    }

    private function example(): array
    {
        Bus::fake();
        ['target' => $target] = $this->pilot();
        $context = ClozePilotContext::query()->orderBy('id')->firstOrFail();

        return [$context, '/api/study/cloze-pilot/'.$target->id.'/contexts/'.$context->id];
    }

    private function generate(string $url, int $version): void
    {
        $id = strtolower((string) Str::ulid());
        $this->postJson($url.'/generations', ['id' => $id, 'kind' => 'speech', 'expectedVersion' => $version])->assertOk();
        $this->mock(FishAudioSpeechGenerator::class)->shouldReceive('generate')->once()->andReturn('audio fixture');
        app(ProcessClozeContextGeneration::class)->handle($id);
    }

    private function save(string $url, int $version, array $content): array
    {
        return $this->putJson($url, ['action' => 'save', 'expectedVersion' => $version, 'content' => $content])
            ->assertOk()->json('context.draft');
    }

    private function publish(string $url, int $version): array
    {
        return $this->putJson($url, ['action' => 'publish', 'expectedVersion' => $version])
            ->assertOk()->json('context.published');
    }
}
