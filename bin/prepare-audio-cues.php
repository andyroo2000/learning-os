<?php

use App\Support\Audio\AudioCue;
use Symfony\Component\Process\Process;

require __DIR__.'/../vendor/autoload.php';

function prepareThinkingClock(string $cueDirectory): void
{
    // Fetch licensed source during setup/build; do not redistribute the loose MP3 in git.
    $source = json_decode(file_get_contents($cueDirectory.'/thinking-clock-source.json'), true, flags: JSON_THROW_ON_ERROR);
    $downloadPath = tempnam(sys_get_temp_dir(), 'thinking-clock-');
    if ($downloadPath === false) {
        throw new RuntimeException('Could not create a temporary audio download.');
    }

    try {
        $download = new Process([
            'curl', '--fail', '--location', '--silent', '--show-error', '--retry', '3',
            '--connect-timeout', '15', '--max-time', '60', '--output', $downloadPath, $source['audioUrl'],
        ]);
        $download->setTimeout(270)->mustRun();
        if (! hash_equals($source['sourceSha256'], hash_file('sha256', $downloadPath))) {
            throw new RuntimeException('Thinking clock source checksum does not match the approved recording.');
        }

        foreach (AudioCue::cases() as $cue) {
            if (str_starts_with($cue->value, 'thinking-clock')) {
                // Cue metadata includes MP3 padding; content lengths are whole seconds.
                encodeThinkingClock($downloadPath, $cueDirectory.'/'.$cue->value.'.mp3', (int) round($cue->durationSeconds()));
            }
        }
    } finally {
        unlink($downloadPath);
    }
}

function encodeThinkingClock(string $sourcePath, string $outputPath, int $seconds): void
{
    // This gain preserves audition 2's level for the checksum-pinned source.
    $fadeStart = number_format($seconds - 0.02, 2, '.', '');
    $encode = new Process([
        'ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-i', $sourcePath,
        '-af', "aformat=sample_rates=44100:channel_layouts=mono,atrim=duration={$seconds},volume=1.2718487,afade=t=in:d=0.02,afade=t=out:st={$fadeStart}:d=0.02",
        '-ac', '2', '-ar', '44100', '-c:a', 'libmp3lame', '-b:a', '128k', $outputPath,
    ]);
    $encode->mustRun();
}

prepareThinkingClock(__DIR__.'/../resources/audio/cues');
