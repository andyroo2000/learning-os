<?php

namespace App\Domain\Study\Support;

use App\Domain\Study\Results\DailyAudioAmbienceBoundary;
use LogicException;

final class DailyAudioAmbienceTimeline
{
    private array $questions = [];

    private ?float $start = null;

    public function boundary(DailyAudioAmbienceBoundary $boundary, float $time): void
    {
        match ($boundary->operation) {
            'start' => $this->begin($time, true),
            'resume' => $this->begin($time, false),
            'end' => $this->end($time),
        };
    }

    private function begin(float $time, bool $newQuestion): void
    {
        if ($this->start !== null) {
            throw new LogicException('Daily Audio ambience sections cannot overlap.');
        }
        if ($newQuestion) {
            $this->questions[] = [];
        }
        if ($this->questions === []) {
            throw new LogicException('Daily Audio ambience cannot resume before a question.');
        }
        $this->start = $time;
    }

    private function end(float $time): void
    {
        if ($this->start === null || $time - $this->start < 3) {
            throw new LogicException('Unbalanced Daily Audio ambience boundaries.');
        }
        $this->questions[array_key_last($this->questions)][] = ['start' => $this->start, 'end' => $time];
        $this->start = null;
    }

    /** @return list<list<array{start: float, end: float}>> */
    public function questions(): array
    {
        if ($this->start !== null) {
            throw new LogicException('Daily Audio ambience must end before persistence.');
        }

        return $this->questions;
    }
}
