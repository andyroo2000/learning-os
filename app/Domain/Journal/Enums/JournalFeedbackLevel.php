<?php

namespace App\Domain\Journal\Enums;

enum JournalFeedbackLevel: string
{
    case Gentle = 'gentle';
    case Balanced = 'balanced';
    case Thorough = 'thorough';

    public static function resolve(?string $value): self
    {
        return self::tryFrom($value ?? '') ?? self::Balanced;
    }

    public function segmentKinds(): array
    {
        return $this === self::Gentle ? ['plain', 'correction'] : ['plain', 'correction', 'optional'];
    }
}
