<?php

namespace Tests\Unit\Domain\Study;

use App\Domain\Study\Support\RestaurantAmbienceSelector;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;

class RestaurantAmbienceSelectorTest extends TestCase
{
    public function test_selection_is_proportional_to_the_five_approved_source_lengths(): void
    {
        $selector = new RestaurantAmbienceSelector(new Randomizer(new Mt19937(8123)));
        $catalog = $selector::catalog();
        $this->assertSame(['01-nara', '02-soba-lunch', '04-tokyo-diner', '01-japanese-restaurant', '02-tokyo-restaurant'], array_column($catalog, 'id'));
        $counts = array_fill_keys(array_column($catalog, 'id'), 0);
        for ($i = 0; $i < 20000; $i++) {
            $counts[$selector->recording()['id']]++;
        }
        $total = array_sum(array_column($catalog, 'seconds'));
        foreach ($catalog as $source) {
            $this->assertEqualsWithDelta($source['seconds'] / $total, $counts[$source['id']] / 20000, 0.015);
            $this->assertSame($source['preparedSha256'], hash_file('sha256', resource_path('audio/ambience/'.$source['id'].'.mp3')));
        }
    }

    public function test_offsets_prefer_unused_portions_and_stay_within_the_recording(): void
    {
        $selector = new RestaurantAmbienceSelector(new Randomizer(new Mt19937(123)));
        $source = $selector::catalog()[0];
        $offsets = [];
        for ($i = 0; $i < 8; $i++) {
            $offset = $selector->offset($source, 30);
            $this->assertGreaterThanOrEqual(0, $offset);
            $this->assertLessThan($source['loopSeconds'], $offset + 30);
            foreach ($offsets as $previous) {
                $this->assertGreaterThanOrEqual(30, abs($offset - $previous));
            }
            $offsets[] = $offset;
        }
        $this->assertSame(0.0, $selector->offset($source, 900));
    }
}
