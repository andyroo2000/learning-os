<?php

namespace App\Domain\Study\Support;

use Random\Randomizer;

final class RestaurantAmbienceSelector
{
    /** @var array<string, list<array{start: float, end: float}>> */
    private array $used = [];

    public function __construct(private readonly Randomizer $random = new Randomizer) {}

    /** @return list<array{id: string, seconds: float, loopSeconds: float}> */
    public static function catalog(): array
    {
        return json_decode(file_get_contents(resource_path('audio/ambience/catalog.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array{id: string, seconds: float, loopSeconds: float} */
    public function recording(): array
    {
        $catalog = self::catalog();
        $weights = array_map(static fn (array $source): int => (int) round($source['seconds'] * 1000), $catalog);
        $ticket = $this->random->getInt(1, array_sum($weights));
        foreach ($catalog as $index => $source) {
            $ticket -= $weights[$index];
            if ($ticket <= 0) {
                return $source;
            }
        }
        throw new \LogicException('Restaurant catalogue has no weighted selection.');
    }

    /** @param array{id: string, seconds: float, loopSeconds: float} $source */
    public function offset(array $source, float $length): float
    {
        $maximum = max(0, (int) floor(($source['loopSeconds'] - $length - 0.1) * 1000));
        $best = 0.0;
        $leastOverlap = INF;
        for ($attempt = 0; $attempt < 24; $attempt++) {
            $candidate = $this->random->getInt(0, $maximum) / 1000;
            $overlap = $this->overlap($source['id'], $candidate, $length);
            if ($overlap < $leastOverlap) {
                $best = $candidate;
                $leastOverlap = $overlap;
            }
        }
        $history = $this->used[$source['id']] ?? [];
        $history[] = ['start' => $best, 'end' => $best + $length];
        $this->used[$source['id']] = array_slice($history, -12);

        return $best;
    }

    private function overlap(string $id, float $start, float $length): float
    {
        return array_sum(array_map(
            static fn (array $used): float => max(0, min($start + $length, $used['end']) - max($start, $used['start'])),
            $this->used[$id] ?? [],
        ));
    }
}
