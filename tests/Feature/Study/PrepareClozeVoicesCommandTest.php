<?php

namespace Tests\Feature\Study;

use App\Domain\Study\ClozePilot\ClozeContextContent;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ClozeVoiceVariant;
use App\Domain\Study\Support\StudyCardGenerationDefaults;
use App\Jobs\GenerateClozeVoiceVariant;
use App\Models\User;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

final class PrepareClozeVoicesCommandTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_preview_is_read_only_and_apply_interleaves_only_the_approved_originals(): void
    {
        $this->freezeTime();
        [$userId, $rows] = $this->fixture();
        $rows = array_reverse(array_slice($rows, 0, 2));
        $rows[0] = array_map('strtoupper', $rows[0]);
        $total = 2 * (count(StudyCardGenerationDefaults::VOICE_IDS) - 1);
        $preview = $this->invoke($userId, $rows);
        $this->assertStringContainsString("Dry run. 2 contexts, 0 ready, 0 pending, $total missing, $total planned", $preview);
        $this->assertDatabaseCount('cloze_voice_variants', 0);
        Bus::assertNothingDispatched();

        $this->assertStringContainsString("Requested $total jobs.", $this->invoke($userId, $rows, ['--apply' => true]));
        $variants = ClozeVoiceVariant::all()->keyBy('id');
        $this->assertCount($total, $variants);
        $jobs = Bus::dispatched(GenerateClozeVoiceVariant::class)->sortBy('delay')->values();
        $this->assertCount($total, $jobs);
        foreach ($jobs as $index => $job) {
            $this->assertSame(strtolower($rows[$index % 2]['id']), $variants[$job->variantId]->context_id);
            $this->assertTrue($job->afterCommit);
        }
        Bus::fake();
        $again = $this->invoke($userId, $rows, ['--apply' => true]);
        $this->assertStringContainsString("$total pending, 0 missing, 0 planned. Requested 0 jobs.", $again);
        Bus::assertNothingDispatched();
    }

    public function test_retries_request_unfinished_speakers_only(): void
    {
        [$userId, $rows] = $this->fixture();
        $manifest = [$rows[0]];
        $this->invoke($userId, $manifest, ['--apply' => true]);
        $missing = ClozeVoiceVariant::query()->firstOrFail();
        ClozeVoiceVariant::query()->where('id', '!=', $missing->id)->update(['media_asset_id' => $rows[1]['original']]);
        app(UniqueLock::class)->release(new GenerateClozeVoiceVariant($missing->id));
        Bus::fake();
        $retry = $this->invoke($userId, $manifest, ['--retry-missing' => true, '--apply' => true]);
        $this->assertStringContainsString('1 pending, 0 missing, 1 planned. Requested 1 jobs.', $retry);
        Bus::assertDispatchedTimes(GenerateClozeVoiceVariant::class, 1);
        Bus::assertDispatched(GenerateClozeVoiceVariant::class, fn ($job) => $job->variantId === $missing->id);
    }

    public function test_bad_json_missing_fields_and_duplicate_contexts_fail_closed(): void
    {
        [$userId, $rows] = $this->fixture();
        foreach (['{', '{}', [], [['id' => $rows[0]['id']]], [$rows[0], array_map('strtoupper', $rows[0])],
            [[...$rows[0], 'id' => 'invalid']], [[...$rows[0], 'voice' => 'other']]] as $manifest) {
            $this->invoke($userId, $manifest, ['--apply' => true], 1);
        }
        $this->assertDatabaseCount('cloze_voice_variants', 0);
        Bus::assertNothingDispatched();
    }

    public function test_foreign_ownership_or_a_changed_last_row_aborts_the_entire_manifest(): void
    {
        [$userId, $rows, $card] = $this->fixture();
        $this->invoke(User::factory()->create()->id, $rows, ['--apply' => true], 1);
        foreach (['target', 'id', 'original'] as $key) {
            $invalid = $rows;
            $invalid[2][$key] = (string) Str::ulid();
            $this->invoke($userId, $invalid, ['--apply' => true], 1);
        }
        $card->mediaAssets()->detach($rows[2]['original']);
        $error = $this->invoke($userId, $rows, ['--apply' => true], 1);
        $this->assertStringContainsString('Manifest row 3', $error);
        $this->assertDatabaseCount('cloze_voice_variants', 0);
        Bus::assertNothingDispatched();
    }

    public function test_only_unedited_enabled_generated_sato_contexts_are_eligible(): void
    {
        [$userId, $rows] = $this->fixture();
        $last = ClozePilotContext::query()->findOrFail($rows[2]['id']);
        $published = $last->published_content;
        foreach ([
            ['editor_version' => 4], ['evidence_version' => 2], ['revision' => 2], ['draft' => $published],
            ['disabled_at' => now()], ['removed_at' => now()],
            ['published_content' => [...$published, 'audio_source' => 'imported']],
            ['published_content' => [...$published, 'voice_id' => StudyCardGenerationDefaults::VOICE_IDS[1]]],
            ['published_content' => [...$published, 'random_voice' => false]],
        ] as $change) {
            $last->forceFill($change)->saveOrFail();
            $this->invoke($userId, $rows, ['--apply' => true], 1);
            $last->forceFill(['editor_version' => 3, 'evidence_version' => 1, 'revision' => 1, 'draft' => null,
                'disabled_at' => null, 'removed_at' => null, 'published_content' => $published])->saveOrFail();
        }
        $this->assertDatabaseCount('cloze_voice_variants', 0);
        Bus::assertNothingDispatched();
    }

    private function fixture(): array
    {
        ['user' => $user, 'production' => $card] = $this->pilot();
        Bus::fake();
        $rows = [];
        foreach (ClozePilotContext::all() as $context) {
            $context->editor_version = 3;
            $context->published_content = [
                ...ClozeContextContent::published($context),
                'audio_source' => 'generated', 'voice_id' => StudyCardGenerationDefaults::VOICE_ID,
            ];
            $context->saveOrFail();
            $rows[] = ['id' => $context->id, 'target' => $context->target_id, 'original' => $context->published_content['audio_asset_id']];
        }

        return [$user->id, $rows, $card];
    }

    private function invoke(int $userId, string|array $manifest, array $options = [], int $expected = 0): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cloze-voices-');
        try {
            file_put_contents($path, is_string($manifest) ? $manifest : json_encode($manifest, JSON_THROW_ON_ERROR));
            $exit = Artisan::call('study:prepare-cloze-voices', ['userId' => $userId, '--manifest' => $path, ...$options]);
            $output = Artisan::output();
            $this->assertSame($expected, $exit, $output);

            return $output;
        } finally {
            unlink($path);
        }
    }
}
