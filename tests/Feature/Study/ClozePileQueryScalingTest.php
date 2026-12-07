<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\ClozePilot\EnrollClozePilot;
use App\Domain\Study\Services\StudyPileCounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozePileQueryScalingTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_pile_ready_counts_use_constant_queries_as_families_grow(): void
    {
        ['user' => $user, 'production' => $production, 'definition' => $definition] = $this->pilot();
        $production->forceFill(['new_queue_position' => 0])->saveOrFail();
        [$one, $first] = $this->measure($user->id);
        $this->assertSame(1, $first['uncategorized']['ready_count']);
        for ($index = 1; $index < 10; $index++) {
            $card = Card::factory()->create(['deck_id' => $production->deck_id, 'card_type' => CardType::Cloze, 'new_queue_position' => $index]);
            $copy = [...$definition, 'id' => strtolower((string) Str::ulid()), 'production_card_id' => $card->id, 'recognition_card_ids' => []];
            $copy['contexts'] = array_map(fn ($context) => [...$context, 'id' => strtolower((string) Str::ulid())], $copy['contexts']);
            app(EnrollClozePilot::class)->handle($user->id, $copy);
        }
        [$ten, $second] = $this->measure($user->id);
        $this->assertSame(10, $second['uncategorized']['ready_count']);
        $this->assertGreaterThan(0, $one);
        $this->assertSame($one, $ten);
    }

    private function measure(int $userId): array
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $counts = app(StudyPileCounts::class)->forUser($userId, true);

            return [count(DB::getQueryLog()), $counts];
        } finally {
            DB::disableQueryLog();
        }
    }
}
