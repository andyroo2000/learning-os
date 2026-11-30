<?php

namespace App\Jobs;

use App\Domain\Study\Models\DailyAudioPracticeTrack;
use App\Support\Audio\JevAudioPilot;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

final class AuditDailyAudioCues implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $trackId) {}

    public function handle(JevAudioPilot $pilot): void
    {
        if (! config('daily_audio.jev_cues')) {
            return;
        }
        $track = DailyAudioPracticeTrack::find($this->trackId);
        $pairs = collect($track?->script_units_json)->where('type', 'L2')
            ->filter(fn ($unit) => filled($unit['text'] ?? null) && filled($unit['translation'] ?? null))
            ->unique(fn ($unit) => serialize([$unit['text'], $unit['translation']]));
        foreach ($pairs as $index => $pair) {
            if ($pilot->flags($pair['text'], $pair['translation'])) {
                Log::notice('Daily Audio translation flagged for review', ['track_id' => $this->trackId, 'unit_index' => $index]);
            }
        }
    }
}
