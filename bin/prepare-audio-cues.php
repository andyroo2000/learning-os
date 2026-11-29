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
        encodeFourTicks($cueDirectory);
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

function encodeFourTicks(string $directory): void
{
    // Same natural tick and gain as the approved B audition; speech replaces beat five.
    $filter = '[0:a]atrim=start=0.275476:end=0.595,asetpts=PTS-STARTPTS,'
        .'afade=t=in:d=0.004,afade=t=out:st=0.3155:d=0.004,volume=0.72,asplit=4[a][b][c][d];'
        .'[b]adelay=1000:all=1[b1];[c]adelay=2000:all=1[c1];[d]adelay=3000:all=1[d1];'
        .'[a][b1][c1][d1]amix=inputs=4:normalize=0,apad=whole_dur=4[out]';
    (new Process([
        'ffmpeg', '-v', 'error', '-y', '-i', $directory.'/thinking-clock-sentence.mp3',
        '-filter_complex', $filter, '-map', '[out]', '-ar', '44100', '-ac', '2',
        '-t', '4', '-c:a', 'pcm_s16le', $directory.'/four-ticks.wav',
    ]))->mustRun();
}

prepareThinkingClock(__DIR__.'/../resources/audio/cues');
