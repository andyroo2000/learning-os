<?php

namespace App\Domain\Study\Services;

use App\Domain\Study\Results\DailyAudioAmbienceBoundary;
use App\Domain\Study\Support\DailyAudioAmbienceTimeline;
use App\Domain\Study\Support\RestaurantAmbienceSelector;
use App\Support\Audio\AudioTrackEffects;
use Symfony\Component\Process\Process;

final class DailyAudioAmbienceMixer implements AudioTrackEffects
{
    public function __construct(private readonly RestaurantAmbienceSelector $selector = new RestaurantAmbienceSelector) {}

    public function apply(string $path, array $units, array $timings): array
    {
        $questions = $this->questions($units, $timings);
        $selections = [];
        $layers = [];
        foreach ($questions as $spans) {
            $source = $this->selector->recording();
            $length = array_sum(array_map(fn (array $span): float => $span['end'] - $span['start'], $spans));
            $offset = $this->selector->offset($source, $length);
            foreach ($spans as $span) {
                $layer = dirname($path).'/ambience-'.count($layers).'.wav';
                $this->renderExcerpt($source['id'], $offset, $span, $layer);
                $layers[] = ['path' => $layer, 'start' => $span['start']];
                $selections[] = ['recording' => $source['id'], 'offset' => $offset, ...$span];
                $offset = fmod($offset + $span['end'] - $span['start'], $source['loopSeconds']);
            }
        }
        if ($layers !== []) {
            $this->mixLayers($path, $layers);
        }

        return ['ambienceVersion' => 1, 'ambienceSelections' => $selections];
    }

    /** @return list<list<array{start: float, end: float}>> */
    private function questions(array $units, array $timings): array
    {
        $ends = array_column($timings, 'endTime', 'unitIndex');
        $elapsed = 0.0;
        $timeline = new DailyAudioAmbienceTimeline;
        foreach ($units as $index => $unit) {
            if ($unit instanceof DailyAudioAmbienceBoundary) {
                $timeline->boundary($unit, $elapsed);
            }
            $elapsed = ($ends[$index] ?? $elapsed * 1000) / 1000;
        }

        return $timeline->questions();
    }

    private function renderExcerpt(string $id, float $offset, array $span, string $output): void
    {
        $length = $span['end'] - $span['start'];
        $fade = $length - 3;
        $this->run([
            'ffmpeg', '-v', 'error', '-y', '-stream_loop', '-1', '-ss', (string) $offset,
            '-i', resource_path('audio/ambience/'.$id.'.mp3'), '-t', (string) $length,
            '-af', "afade=t=in:d=0.65:curve=hsin,afade=t=out:st={$fade}:d=3:curve=hsin",
            '-ar', '44100', '-ac', '2', '-c:a', 'pcm_s16le', $output,
        ]);
    }

    private function mixLayers(string $path, array $layers): void
    {
        // Group layers to keep FFmpeg's open inputs and memory bounded for long editions.
        foreach (array_chunk($layers, 12) as $batch) {
            $command = ['ffmpeg', '-v', 'error', '-y', '-i', $path];
            $filters = [];
            $inputs = '[0:a]';
            foreach ($batch as $index => $layer) {
                array_push($command, '-i', $layer['path']);
                $input = $index + 1;
                $delay = (int) round($layer['start'] * 44100);
                $filters[] = "[{$input}:a]adelay={$delay}S:all=1[a{$input}]";
                $inputs .= "[a{$input}]";
            }
            $count = count($batch) + 1;
            $filters[] = "{$inputs}amix=inputs={$count}:duration=first:normalize=0[out]";
            $output = dirname($path).'/mixed.wav';
            array_push($command, '-filter_complex', implode(';', $filters), '-map', '[out]', '-c:a', 'pcm_f32le', $output);
            $this->run($command);
            // Subsequent batches read lossless PCM, avoiding repeated MP3 encodes.
            rename($output, $path);
        }
        $output = dirname($path).'/mixed.mp3';
        $credits = implode('; ', array_map(
            fn (array $source): string => $source['title'].' by '.$source['creator'].' ('.$source['license'].'): '.$source['source'],
            RestaurantAmbienceSelector::catalog(),
        ));
        $this->run(['ffmpeg', '-v', 'error', '-y', '-i', $path, '-af', 'alimiter=limit=0.97:level=false:latency=true',
            '-metadata', 'comment=Restaurant backgrounds adapted from: '.$credits,
            '-c:a', 'libmp3lame', '-b:a', '128k', $output]);
        rename($output, $path);
    }

    private function run(array $command): void
    {
        (new Process($command))->setTimeout(180)->mustRun();
    }
}
