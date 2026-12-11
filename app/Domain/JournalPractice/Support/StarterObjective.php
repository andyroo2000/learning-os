<?php

namespace App\Domain\JournalPractice\Support;

enum StarterObjective: string
{
    case Destination = 'destination-ni-iku';
    case Good = 'ii-polite-past';
    case Adjective = 'regular-i-adjective-polite-past';
    case Negative = 'i-adjective-negative-past';

    public static function choices(): array
    {
        return ['none', ...array_column(self::cases(), 'value')];
    }

    public static function fromTopic(?array $topic, array $segments): ?self
    {
        if (($topic['kind'] ?? null) !== 'correction' || count($topic['sourceIndexes'] ?? []) !== 1) {
            return null;
        }
        $objective = self::tryFrom($topic['starterObjective'] ?? '');

        return $objective?->explains($segments, $topic['sourceIndexes'][0]) ? $objective : null;
    }

    public function explains(array $segments, int $index): bool
    {
        $segment = $segments[$index] ?? [];
        if (($segment['kind'] ?? null) !== 'correction' || ! is_string($segment['replacement'] ?? null)) {
            return false;
        }
        // A highlight can cover only the particle or ending. Only unchanged adjacent
        // text can supply context. The replacement must explain the entire edit.
        $left = mb_substr(self::plainNeighbour($segments, $index - 1), -32);
        $right = mb_substr(self::plainNeighbour($segments, $index + 1), 0, 32);
        $original = $left.$segment['text'].$right;
        $corrected = $left.$segment['replacement'].$right;
        [$pattern, $forms] = match ($this) {
            self::Destination => ['/を(?=(?:行|い)(?:く|きます|きました|った|って))/u', ['に']],
            self::Good => ['/(?:いい|よい|良い)でした/u', ['よかったです', '良かったです']],
            self::Adjective => ['/(?<![なよい良])いでした/u', ['かったです']],
            self::Negative => ['/(?<![たよ良])くないでした/u', ['くなかったです']],
        };

        return preg_match_all($pattern, $original) === 1
            && in_array($corrected, array_map(fn ($form) => preg_replace($pattern, $form, $original), $forms), true);
    }

    private static function plainNeighbour(array $segments, int $index): string
    {
        $neighbour = $segments[$index] ?? [];

        return ($neighbour['kind'] ?? null) === 'plain' ? $neighbour['text'] : '';
    }
}
