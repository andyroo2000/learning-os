<?php

namespace Tests\Feature\Study;

use App\Domain\Study\ClozePilot\ClozeContextGeneration;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ProcessClozeContextGeneration;
use App\Domain\Study\Services\FishAudioSpeechGenerator;
use App\Domain\Study\Services\OpenAiStudyCardGenerator;
use App\Domain\Study\Support\StudyCardGenerationDefaults;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeContextGeneratedContentTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_full_sentence_speech_is_retained_in_draft_then_published_explicitly(): void
    {
        Bus::fake();
        ['target' => $target, 'production' => $card] = $this->pilot();
        $context = ClozePilotContext::query()->where('target_id', $target->id)->firstOrFail();
        $sentence = $context->bundle['answer']['restoredText'];
        $id = $this->requestGeneration($target->id, $context->id, 'speech');
        $voice = ClozeContextGeneration::findOrFail($id)->input['voice_id'];
        $this->assertContains($voice, StudyCardGenerationDefaults::VOICE_IDS);
        $this->mock(FishAudioSpeechGenerator::class)->shouldReceive('generate')->once()
            ->with($sentence, $voice)->andReturn('generated audio fixture');
        app(ProcessClozeContextGeneration::class)->handle($id);
        $draft = $context->fresh()->draft;
        $this->assertSame($voice, $draft['voice_id']);
        $this->assertSame($sentence, $draft['audio_text']);
        $this->assertSame('generated', $draft['audio_source']);
        $this->assertTrue($card->mediaAssets()->whereKey($draft['audio_asset_id'])->exists());
        $this->assertSame($context->bundle, $context->fresh()->bundle);
        $this->putJson('/api/study/cloze-pilot/'.$target->id.'/contexts/'.$context->id, [
            'action' => 'publish', 'expectedVersion' => 1,
        ])->assertOk()->assertJsonPath('context.revision', 2)->assertJsonPath('context.bundle.answer.answerAudio.source', 'generated');
    }

    public function test_furigana_and_translation_are_generated_for_exact_sentence_only(): void
    {
        Bus::fake();
        ['target' => $target] = $this->pilot();
        $context = ClozePilotContext::query()->where('target_id', $target->id)->firstOrFail();
        $sentence = $context->bundle['answer']['restoredText'];
        $reading = $context->bundle['answer']['restoredTextReading'];
        $this->mock(OpenAiStudyCardGenerator::class)->shouldReceive('generateJson')->once()
            ->withArgs(fn (string $system, string $prompt): bool => json_decode($prompt, true)['sentence'] === $sentence)
            ->andReturn(json_encode(['reading' => $reading, 'translation' => 'We postponed the game.'], JSON_THROW_ON_ERROR));
        app(ProcessClozeContextGeneration::class)->handle($this->requestGeneration($target->id, $context->id, 'reading'));
        $this->assertSame($reading, $context->fresh()->draft['reading']);
        $this->assertSame('We postponed the game.', $context->fresh()->draft['translation']);
    }

    public function test_generated_reading_cannot_replace_the_sentence(): void
    {
        Bus::fake();
        ['target' => $target] = $this->pilot();
        $context = ClozePilotContext::query()->where('target_id', $target->id)->firstOrFail();
        $this->mock(OpenAiStudyCardGenerator::class)->shouldReceive('generateJson')->once()
            ->andReturn('{"reading":"different sentence","translation":"Different."}');
        $id = $this->requestGeneration($target->id, $context->id, 'reading');
        app(ProcessClozeContextGeneration::class)->handle($id);
        $this->assertSame('failed', ClozeContextGeneration::query()->findOrFail($id)->status);
        $this->assertNull($context->fresh()->draft);
    }

    private function requestGeneration(string $target, string $context, string $kind): string
    {
        $id = strtolower((string) Str::ulid());
        $this->postJson('/api/study/cloze-pilot/'.$target.'/contexts/'.$context.'/generations', [
            'id' => $id, 'kind' => $kind, 'expectedVersion' => 0,
        ])->assertOk();

        return $id;
    }
}
