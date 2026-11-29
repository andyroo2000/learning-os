<?php

namespace App\Support\Audio;

enum AudioCue: string
{
    case FourTicks = 'four-ticks';

    case SingleBell = 'single-bell';
    case TwoToneChime = 'two-tone-chime';
    case ThinkingClock = 'thinking-clock';
    case ThinkingClockWord = 'thinking-clock-word';
    case ThinkingClockPhrase = 'thinking-clock-phrase';
    case ThinkingClockSentence = 'thinking-clock-sentence';
    case ThinkingClockLongSentence = 'thinking-clock-long-sentence';

    public function path(): string
    {
        return resource_path('audio/cues/'.$this->value.($this === self::FourTicks ? '.wav' : '.mp3'));
    }

    public function durationSeconds(): float
    {
        // Includes MP3 padding; assembly measures the bundled file for exact timing.
        return match ($this) {
            self::FourTicks => 4.0,
            self::SingleBell => 2.38,
            self::TwoToneChime => 2.98,
            self::ThinkingClock => 10.03,
            self::ThinkingClockWord => 6.03,
            self::ThinkingClockPhrase => 8.05,
            self::ThinkingClockSentence => 12.04,
            self::ThinkingClockLongSentence => 16.04,
        };
    }
}
