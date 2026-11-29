<?php

namespace App\Support\Audio;

final readonly class AudioCueUnit implements AudioScriptUnit
{
    public function __construct(public AudioCue $cue) {}

    /** @return array<string, float|string> */
    public function toArray(): array
    {
        // Existing web/iOS clients treat non-spoken audio as a timed pause.
        // The cue is embedded in the recording; clients never need to play it separately.
        return ['type' => 'pause', 'label' => $this->cue->value, 'seconds' => $this->audioPauseSeconds()];
    }

    public function audioType(): string
    {
        return 'pause';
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

    public function audioPauseSeconds(): float
    {
        return $this->cue->durationSeconds();
    }
}
