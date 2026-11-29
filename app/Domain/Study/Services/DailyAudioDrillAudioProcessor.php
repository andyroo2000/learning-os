<?php

namespace App\Domain\Study\Services;

/** PCM intermediates keep countdown beats and transcript timestamps sample-aligned. */
class DailyAudioDrillAudioProcessor extends DailyAudioAudioProcessor
{
    public function normalize(string $inputPath, string $outputPath): void
    {
        // Trim only the edges, never pauses inside a sentence. Reverse to trim the tail.
        $edge = 'silenceremove=start_periods=1:start_duration=0.01:start_threshold=-50dB:start_silence=0.01';
        $this->run([
            'ffmpeg', '-v', 'error', '-y', '-i', $inputPath,
            '-af', "dynaudnorm=f=150:g=15:p=0.9:m=10,{$edge},areverse,{$edge},areverse",
            '-ar', '44100', '-ac', '2', '-c:a', 'pcm_s16le', '-f', 'wav', $outputPath,
        ]);
    }

    public function silence(float $seconds, string $outputPath): void
    {
        $this->run([
            'ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'anullsrc=r=44100:cl=stereo',
            '-t', (string) $seconds, '-c:a', 'pcm_s16le', '-f', 'wav', $outputPath,
        ]);
    }

    public function duration(string $path): float
    {
        // Container durations include encoder delay; decoded samples do not.
        $pcm = $this->run(['ffmpeg', '-v', 'error', '-i', $path, '-ar', '8000', '-ac', '1', '-f', 's16le', '-']);

        $duration = strlen($pcm) / 16000;
        if ($duration <= 0) {
            throw new \RuntimeException('Audio segment has no decoded samples.');
        }

        return $duration;
    }

    public function concatenate(array $segmentPaths, string $workingDirectory, string $outputPath): void
    {
        $decoded = [];
        foreach (array_unique($segmentPaths) as $path) {
            $target = $workingDirectory.'/pcm-'.count($decoded).'.wav';
            $this->run(['ffmpeg', '-v', 'error', '-y', '-i', $path, '-ar', '44100', '-ac', '2', '-c:a', 'pcm_s16le', $target]);
            $decoded[$path] = $target;
        }
        parent::concatenate(array_map(fn (string $path): string => $decoded[$path], $segmentPaths), $workingDirectory, $outputPath);
    }
}
