<?php

namespace Tests\Unit\Domain\Study;

use App\Domain\Study\Results\DailyAudioScriptUnit;
use App\Domain\Study\Services\DailyAudioAudioProcessor;
use App\Domain\Study\Services\DailyAudioTrackAssembler;
use App\Domain\Study\Services\FishAudioSpeechGenerator;
use App\Support\Audio\AudioCue;
use App\Support\Audio\AudioCueUnit;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class DailyAudioCueAssemblyTest extends TestCase
{
    public function test_cues_reuse_bundled_audio_and_keep_the_full_answer_pause(): void
    {
        Storage::fake('daily-audio-test');
        config()->set('daily_audio.disk', 'daily-audio-test');
        $speech = $this->mock(FishAudioSpeechGenerator::class);
        $speech->shouldNotReceive('generate');
        $speech->shouldNotReceive('generateBatch');
        $audio = new DailyAudioAudioProcessor;
        $units = [
            new AudioCueUnit(AudioCue::SingleBell),
            DailyAudioScriptUnit::pause(4),
            new AudioCueUnit(AudioCue::TwoToneChime),
            new AudioCueUnit(AudioCue::SingleBell),
        ];

        $result = (new DailyAudioTrackAssembler($speech, $audio))->assemble(
            (string) str()->uuid(), (string) str()->uuid(), $units,
        );
        $this->assertSame(0, $result->metadata['uniqueSynthesisCount']);
        $this->assertSame(0, $result->metadata['spokenUnitCount']);
        $this->assertSame([0, 1, 2, 3], array_column($result->timingData, 'unitIndex'));
        $pause = $result->timingData[1];
        $this->assertEqualsWithDelta(4000, $pause['endTime'] - $pause['startTime'], 80);
        $this->assertGreaterThanOrEqual(2300, $pause['startTime']);
        $path = Storage::disk('daily-audio-test')->path($result->storagePath);
        $this->assertEqualsWithDelta(11.7, $audio->duration($path), 0.15);
        // Each bundled cue must remain audible at its own point in the final MP3.
        foreach ([0, 2, 3] as $index) {
            $start = $result->timingData[$index]['startTime'] / 1000 + 0.1;
            $this->assertGreaterThan(0.01, $this->measuredPeak($path, $start));
        }
        $this->assertLessThan(0.001, $this->measuredPeak($path, $pause['startTime'] / 1000 + 1));
    }

    #[DataProvider('thinkingClockDurations')]
    public function test_thinking_clock_plays_for_its_full_duration_and_settles_before_the_answer(AudioCue $cue, int $seconds): void
    {
        Storage::fake('daily-audio-test');
        config()->set('daily_audio.disk', 'daily-audio-test');
        $speech = $this->mock(FishAudioSpeechGenerator::class);
        $speech->shouldNotReceive('generate');
        $speech->shouldNotReceive('generateBatch');
        $audio = new DailyAudioAudioProcessor;
        $result = (new DailyAudioTrackAssembler($speech, $audio))->assemble(
            (string) str()->uuid(), (string) str()->uuid(), [
                new AudioCueUnit(AudioCue::SingleBell),
                DailyAudioScriptUnit::pause(0.25),
                new AudioCueUnit($cue),
                DailyAudioScriptUnit::pause(0.75),
            ],
        );

        $this->assertSame(0, $result->metadata['uniqueSynthesisCount']);
        $this->assertSame(0, $result->metadata['spokenUnitCount']);
        $clock = $result->timingData[2];
        $settle = $result->timingData[3];
        $this->assertEqualsWithDelta($seconds * 1000, $clock['endTime'] - $clock['startTime'], 80);
        $this->assertEqualsWithDelta(750, $settle['endTime'] - $settle['startTime'], 80);
        $path = Storage::disk('daily-audio-test')->path($result->storagePath);
        // Ticks remain audible at the beginning, middle, and end of the answer window.
        foreach ([0.3, $seconds / 2 + 0.3, $seconds - 0.7] as $offset) {
            $this->assertGreaterThan(0.01, $this->measuredPeak($path, $clock['startTime'] / 1000 + $offset));
        }
        $this->assertLessThan(0.001, $this->measuredPeak($path, $settle['startTime'] / 1000 + 0.2));
    }

    public static function thinkingClockDurations(): array
    {
        return [
            'single word' => [AudioCue::ThinkingClockWord, 6],
            'short phrase' => [AudioCue::ThinkingClockPhrase, 8],
            'legacy' => [AudioCue::ThinkingClock, 10],
            'sentence' => [AudioCue::ThinkingClockSentence, 12],
            'long sentence' => [AudioCue::ThinkingClockLongSentence, 16],
        ];
    }

    public function test_assets_are_softened_and_serialize_for_existing_clients(): void
    {
        $audio = new DailyAudioAudioProcessor;
        foreach (AudioCue::cases() as $cue) {
            $this->assertFileExists($cue->path());
            // ffprobe versions differ on counting MP3 encoder padding (up to two frames).
            $this->assertEqualsWithDelta($cue->durationSeconds(), $audio->duration($cue->path()), 2 * 1152 / 44100);
            $this->assertLessThan(0.29, $this->measuredPeak($cue->path(), 0));
            $this->assertSame([
                'type' => 'pause', 'label' => $cue->value, 'seconds' => $cue->durationSeconds(),
            ], (new AudioCueUnit($cue))->toArray());
        }
    }

    private function measuredPeak(string $path, float $start): float
    {
        $process = new Process([
            'ffmpeg', '-hide_banner', '-loglevel', 'error', '-ss', (string) $start,
            '-i', $path, '-t', '0.3', '-ac', '2', '-ar', '44100', '-f', 'f32le', 'pipe:1',
        ]);
        $process->mustRun();
        $samples = unpack('g*', $process->getOutput());
        $this->assertIsArray($samples);
        $this->assertNotEmpty($samples);

        return max(array_map(abs(...), $samples));
    }
}
