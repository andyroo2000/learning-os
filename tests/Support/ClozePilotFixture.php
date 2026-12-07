<?php

namespace Tests\Support;

use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Flashcards\Models\Deck;
use App\Domain\Media\Models\MediaAsset;
use App\Domain\Study\ClozePilot\EnrollClozePilot;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

trait ClozePilotFixture
{
    private function pilot(): array
    {
        config(['cloze-pilot.enabled' => true]);
        Storage::fake('media');
        $user = User::factory()->create();
        $deck = Deck::factory()->for($user)->create();
        $production = Card::factory()->for($deck)->create(['card_type' => CardType::Cloze]);
        $recognition = Card::factory()->for($deck)->create();
        $contexts = [];
        foreach (['雨で', '雪で', '都合で'] as $prefix) {
            $media = MediaAsset::factory()->for($user)->create(['disk' => 'media', 'mime_type' => 'audio/mpeg']);
            Storage::disk('media')->put($media->path, 'verified fixture audio');
            $contexts[] = [
                'id' => strtolower((string) Str::ulid()),
                'cloze_text' => $prefix.'試合を{{c1::延期しました}}。',
                'reading' => $prefix.' 試合[しあい]を 延期[えんき]しました。',
                'translation' => 'We postponed the game.', 'audio_asset_id' => $media->id,
                'audio_text' => $prefix.'試合を延期しました。',
            ];
        }
        $definition = [
            'id' => strtolower((string) Str::ulid()), 'production_card_id' => $production->id,
            'recognition_card_ids' => [$recognition->id], 'label' => '延期する',
            'sense' => 'postpone', 'time_zone' => 'America/New_York', 'contexts' => $contexts,
        ];
        $target = app(EnrollClozePilot::class)->handle($user->id, $definition);
        $this->actingAs($user);

        return compact('user', 'production', 'recognition', 'target', 'definition');
    }

    private function beginPilot(string $targetId): array
    {
        return $this->postJson('/api/study/cloze-pilot/'.$targetId.'/begin')->assertOk()->json('attempt');
    }

    private function actOnPilot(string $targetId, string $attemptId, string $action): TestResponse
    {
        return $this->postJson('/api/study/cloze-pilot/'.$targetId.'/attempts/'.$attemptId, ['action' => $action]);
    }
}
