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
                $layers[] = ['path' => $layer, ...$span];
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
        $bed = $this->buildBed($path, $layers);
        $output = dirname($path).'/mixed.mp3';
        $credits = implode('; ', array_map(
            fn (array $source): string => $source['title'].' by '.$source['creator'].' ('.$source['license'].'): '.$source['source'],
            RestaurantAmbienceSelector::catalog(),
        ));
        $this->run(['ffmpeg', '-v', 'error', '-y', '-i', $path, '-i', $bed,
            '-filter_complex', '[0:a][1:a]amix=inputs=2:duration=first:normalize=0,alimiter=limit=0.97:level=false:latency=true[out]', '-map', '[out]',
            '-metadata', 'comment=Restaurant backgrounds adapted from: '.$credits,
            '-c:a', 'libmp3lame', '-b:a', '128k', $output]);
        if (! rename($output, $path)) {
            throw new \RuntimeException('Mixed Daily Audio could not replace the working track.');
        }
    }

    /** Build one lossless ambience timeline so mixing cost stays linear in track length. */
    private function buildBed(string $path, array $layers): string
    {
        $directory = dirname($path);
        $segments = [];
        $elapsed = 0.0;
        $audio = new DailyAudioDrillAudioProcessor;
        foreach ($layers as $index => $layer) {
            $gap = $layer['start'] - $elapsed;
            if ($gap > 0) {
                $silence = $directory.'/ambience-gap-'.$index.'.wav';
                $audio->silence($gap, $silence);
                $segments[] = $silence;
            }
            $segments[] = $layer['path'];
            $elapsed = $layer['end'];
        }
        $manifest = $directory.'/ambience-concat.txt';
        $contents = implode("\n", array_map(
            fn (string $segment): string => "file '".str_replace("'", "'\\''", $segment)."'", $segments,
        ));
        if (file_put_contents($manifest, $contents) === false) {
            throw new \RuntimeException('Ambience concat manifest could not be written.');
        }
        $bed = $directory.'/ambience-bed.wav';
        $this->run(['ffmpeg', '-v', 'error', '-y', '-f', 'concat', '-safe', '0', '-i', $manifest,
            '-c:a', 'pcm_s16le', $bed]);

        return $bed;
    }

    private function run(array $command): void
    {
        (new Process($command))->setTimeout(180)->mustRun();
    }
}
