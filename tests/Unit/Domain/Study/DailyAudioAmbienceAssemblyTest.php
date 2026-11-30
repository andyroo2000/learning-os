<?php

namespace Tests\Unit\Domain\Study;

use App\Domain\Study\Results\DailyAudioAmbienceBoundary as Boundary;
use App\Domain\Study\Results\DailyAudioScriptUnit as Unit;
use App\Domain\Study\Services\DailyAudioAmbienceMixer;
use App\Domain\Study\Services\DailyAudioAudioProcessor;
use App\Domain\Study\Services\DailyAudioTrackAssembler;
use App\Domain\Study\Services\FishAudioSpeechGenerator;
use App\Domain\Study\Support\RestaurantAmbienceSelector;
use App\Support\Audio\AudioCue;
use App\Support\Audio\AudioCueUnit;
use Illuminate\Support\Facades\Storage;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class DailyAudioAmbienceAssemblyTest extends TestCase
{
    public function test_real_mix_preserves_beats_english_silence_and_continuous_ambience(): void
    {
        Storage::fake('ambience-test');
        config()->set('daily_audio.disk', 'ambience-test');
        $speech = $this->mock(FishAudioSpeechGenerator::class);
        $tone = (new Process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'sine=frequency=1000:duration=0.5', '-f', 'mp3', '-']))->mustRun()->getOutput();
        $speech->shouldReceive('generateBatch')->andReturnUsing(fn (array $batch): array => array_fill_keys(array_keys($batch), $tone));
        $speech->shouldReceive('generate')->andReturn($tone);
        $units = [
            Unit::narration('English', 'fishaudio:english'),
            Boundary::start(), Unit::pause(8), new AudioCueUnit(AudioCue::FourTicks),
            Unit::targetLanguage('日本語', null, 'Japanese', 'fishaudio:japanese', 1),
            Unit::pause(0.55), new AudioCueUnit(AudioCue::FourTicks),
            Unit::targetLanguage('日本語', null, 'Japanese', 'fishaudio:japanese', 1),
            Unit::pause(3), Boundary::end(), new AudioCueUnit(AudioCue::TwoToneChime), Unit::pause(2),
            Unit::narration('English', 'fishaudio:english'),
            Boundary::start(), Unit::pause(3.65),
            Unit::targetLanguage('日本語', null, 'Japanese', 'fishaudio:japanese', 1),
            Unit::pause(3), Boundary::end(),
        ];
        $result = (new DailyAudioTrackAssembler($speech, new DailyAudioAudioProcessor))->assemble((string) str()->uuid(), (string) str()->uuid(), $units);
        $path = Storage::disk('ambience-test')->path($result->storagePath);
        $timings = array_column($result->timingData, null, 'unitIndex');
        $this->assertSame(1, $result->metadata['ambienceVersion']);
        $this->assertCount(2, $result->metadata['ambienceSelections']);
        $this->assertEqualsWithDelta(12000, $timings[4]['startTime'] - $timings[2]['startTime'], 5);
        $this->assertEqualsWithDelta(4000, $timings[3]['endTime'] - $timings[3]['startTime'], 5);
        $this->assertSame($timings[3]['endTime'], $timings[4]['startTime']);
        $this->assertSame($timings[6]['endTime'], $timings[7]['startTime']);
        $this->assertEqualsWithDelta(2000, $timings[11]['endTime'] - $timings[11]['startTime'], 5);
        $this->assertEqualsWithDelta(3650, $timings[15]['startTime'] - $timings[14]['startTime'], 5);
        $this->assertLessThan(0.0001, $this->rms($path, $timings[11]['startTime'] / 1000 + 0.2));
        $this->assertGreaterThan(0.002, $this->rms($path, $timings[2]['startTime'] / 1000 + 3));
        $this->assertLessThan(0.0001, $this->rms($path, $timings[11]['startTime'] / 1000 + 1.7));
        $this->assertGreaterThan(0.002, $this->rms($path, $timings[14]['startTime'] / 1000 + 1.5));
        // The old background finishes before the chime and the two-second silent gap.
        $fade = $timings[8]['startTime'] / 1000;
        $this->assertLessThan($this->rms($path, $fade + 0.1), $this->rms($path, $fade + 2.7));
        foreach ([0, 12] as $index) {
            $start = $timings[$index]['startTime'] / 1000 + 0.1;
            // The mocked English is a pure 1kHz tone. Background chatter adds off-tone energy.
            $this->assertGreaterThan(0.999, $this->tonePurity($path, $start));
        }
    }

    public function test_four_ticks_end_on_the_missing_fifth_beat(): void
    {
        $path = AudioCue::FourTicks->path();
        for ($beat = 0; $beat < 4; $beat++) {
            $this->assertGreaterThan(0.005, $this->rms($path, $beat + 0.04));
            $this->assertLessThan(0.0001, $this->rms($path, $beat + 0.6));
        }
        $this->assertEqualsWithDelta(4.0, (new DailyAudioAudioProcessor)->duration($path), 0.001);
    }

    public function test_long_sections_wrap_the_short_recording_without_dead_air(): void
    {
        Storage::fake('ambience-loop');
        $path = Storage::disk('ambience-loop')->path('track.mp3');
        (new DailyAudioAudioProcessor)->silence(120, $path);
        $selector = new RestaurantAmbienceSelector(new Randomizer(new Mt19937(5)));
        $result = (new DailyAudioAmbienceMixer($selector))->apply(
            $path, [Boundary::start(), Unit::pause(60), Unit::pause(60), Boundary::end()],
            [['unitIndex' => 1, 'startTime' => 0, 'endTime' => 60000], ['unitIndex' => 2, 'startTime' => 60000, 'endTime' => 120000]],
        );
        $this->assertSame('02-tokyo-restaurant', $result['ambienceSelections'][0]['recording']);
        $this->assertGreaterThan(0.002, $this->rms($path, 100));
        $this->assertLessThan(0.0005, $this->rms($path, 119.8));
        $this->assertEqualsWithDelta(120, (new DailyAudioAudioProcessor)->duration($path), 0.06);
    }

    public function test_many_background_sections_keep_their_timing_in_one_bed(): void
    {
        Storage::fake('ambience-many');
        $path = Storage::disk('ambience-many')->path('track.mp3');
        (new DailyAudioAudioProcessor)->silence(120, $path);
        $units = [];
        $timings = [];
        for ($section = 0; $section < 30; $section++) {
            array_push($units, Boundary::start(), Unit::pause(3), Boundary::end(), Unit::pause(1));
            $timings[] = ['unitIndex' => $section * 4 + 1, 'startTime' => $section * 4000, 'endTime' => $section * 4000 + 3000];
            $timings[] = ['unitIndex' => $section * 4 + 3, 'startTime' => $section * 4000 + 3000, 'endTime' => ($section + 1) * 4000];
        }
        $selector = new RestaurantAmbienceSelector(new Randomizer(new Mt19937(6)));
        $result = (new DailyAudioAmbienceMixer($selector))->apply($path, $units, $timings);
        $this->assertCount(30, $result['ambienceSelections']);
        foreach ([0, 14, 29] as $section) {
            $this->assertGreaterThan(0.001, $this->rms($path, $section * 4 + 0.8));
            $this->assertLessThan(0.0001, $this->rms($path, $section * 4 + 3.3));
        }
        $this->assertEqualsWithDelta(120, (new DailyAudioAudioProcessor)->duration($path), 0.06);
    }

    private function tonePurity(string $path, float $start): float
    {
        $samples = $this->samples($path, $start);
        $sine = 0.0;
        $cosine = 0.0;
        foreach ($samples as $index => $sample) {
            $phase = 2 * M_PI * 1000 * $index / 8000;
            $sine += $sample * sin($phase);
            $cosine += $sample * cos($phase);
        }
        $energy = array_sum(array_map(fn (float $x): float => $x * $x, $samples));

        return 2 * ($sine ** 2 + $cosine ** 2) / (count($samples) * $energy);
    }

    private function rms(string $path, float $start): float
    {
        $samples = $this->samples($path, $start);

        return sqrt(array_sum(array_map(fn (float $x): float => $x * $x, $samples)) / count($samples));
    }

    private function samples(string $path, float $start): array
    {
        $raw = (new Process(['ffmpeg', '-v', 'error', '-i', $path, '-ss', (string) $start, '-t', '0.15', '-ar', '8000', '-ac', '1', '-f', 'f32le', '-']))->mustRun()->getOutput();

        return array_values(unpack('g*', $raw));
    }
}
