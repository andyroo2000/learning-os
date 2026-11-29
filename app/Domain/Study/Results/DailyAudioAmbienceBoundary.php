<?php

namespace App\Domain\Study\Results;

use App\Support\Audio\AudioScriptUnit;

final readonly class DailyAudioAmbienceBoundary implements AudioScriptUnit
{
    private function __construct(public string $operation) {}

    public static function start(): self
    {
        return new self('start');
    }

    public static function resume(): self
    {
        return new self('resume');
    }

    public static function end(): self
    {
        return new self('end');
    }

    public function audioType(): string
    {
        return 'marker';
    }

    public function audioText(): ?string
    {
        return null;
    }

    public function audioVoiceId(): ?string
    {
        return null;
    }

    public function audioSpeed(): ?float
    {
        return null;
    }

    public function audioPauseSeconds(): ?float
    {
        return null;
    }

    /** @return array{type: string, label: string} */
    public function toArray(): array
    {
        // Rendering controls remain invisible in the spoken transcript.
        return ['type' => 'marker', 'label' => ''];
    }
}
