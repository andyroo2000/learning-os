<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Flashcards\Models\Deck;
use App\Domain\Media\Models\MediaAsset;
use App\Domain\Study\ClozePilot\ClozeContextRevision;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ClozeConversionSourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_source_identity_survives_conversion_history_and_exact_retry(): void
    {
        [$url, $input, $card] = $this->fixture();
        $input['contexts'][0]['sourceCardId'] = strtoupper($card->id);
        $input['contexts'][0]['sourceRevision'] = (string) $card->content_revision;
        $this->preview($url, $input)->assertOk();
        $input['contexts'][0]['sourceCardId'] = $card->id;
        $input['contexts'][0]['sourceRevision'] = $card->content_revision;
        $this->preview($url, $input)->assertOk();
        $this->postJson($url.'/apply')->assertOk();
        $this->postJson($url.'/apply')->assertOk();
        $context = ClozePilotContext::query()->sole();
        $this->assertSame($card->id, $context->published_content['source_card_id']);
        $this->assertSame($card->content_revision, $context->published_content['source_revision']);
        $this->assertSame($context->published_content, ClozeContextRevision::query()->sole()->content);
    }

    public function test_unselected_source_and_missing_revision_are_rejected_without_writes(): void
    {
        [$url, $input] = $this->fixture();
        $input['contexts'][0]['sourceCardId'] = (string) Str::ulid();
        $this->preview($url, $input)->assertUnprocessable();
        $input['contexts'][0]['sourceRevision'] = 1;
        $this->preview($url, $input)->assertUnprocessable();
        $this->assertDatabaseCount('cloze_conversion_plans', 0);
        $this->assertDatabaseCount('cloze_pilot_targets', 0);
    }

    public function test_stale_source_is_rejected_at_preview_and_apply(): void
    {
        [$url, $input, $card] = $this->fixture();
        $input['contexts'][0]['sourceCardId'] = $card->id;
        $input['contexts'][0]['sourceRevision'] = $card->content_revision + 1;
        $this->preview($url, $input)->assertConflict()->assertJsonPath('reason', 'source_changed');
        $input['contexts'][0]['sourceRevision'] = $card->content_revision;
        $this->preview($url, $input)->assertOk();
        Card::query()->whereKey($card->id)->update(['content_revision' => $card->content_revision + 1]);
        $this->postJson($url.'/apply')->assertConflict()->assertJsonPath('reason', 'conversion_stale');
        $this->assertDatabaseCount('cloze_pilot_targets', 0);
    }

    public function test_arbitrary_content_cannot_inject_source_provenance(): void
    {
        [$url, $input] = $this->fixture();
        $input['contexts'][0]['content']['source_card_id'] = (string) Str::ulid();
        $input['contexts'][0]['content']['source_revision'] = 999;
        $this->preview($url, $input)->assertOk();
        $this->postJson($url.'/apply')->assertOk();
        $this->assertArrayNotHasKey('source_card_id', ClozePilotContext::query()->sole()->published_content);
    }

    private function preview(string $url, array $input): TestResponse
    {
        return $this->putJson($url, ['sameSenseConfirmed' => true, 'definition' => $input]);
    }

    private function fixture(): array
    {
        Storage::fake('media');
        $user = User::factory()->create();
        $deck = Deck::factory()->for($user)->create();
        $card = Card::factory()->for($deck)->create(['card_type' => CardType::Cloze]);
        $audio = MediaAsset::factory()->for($user)->create(['disk' => 'media', 'mime_type' => 'audio/mpeg']);
        Storage::disk('media')->put($audio->path, 'full sentence audio');
        $input = ['targetId' => (string) Str::ulid(), 'productionCardId' => $card->id,
            'recognitionCardIds' => [], 'retireProductionCardIds' => [], 'roles' => [],
            'label' => '延期する', 'reading' => 'えんきする', 'sense' => 'postpone', 'timeZone' => 'America/New_York',
            'contexts' => [['id' => (string) Str::ulid(), 'content' => [
                'sentence' => '試合を延期した。', 'blank_start' => 3, 'blank_length' => 4,
                'reading' => '試合[しあい]を 延期[えんき]した。', 'translation' => 'We postponed the game.',
                'audio_asset_id' => $audio->id, 'audio_text' => '試合を延期した。',
            ]]]];
        $this->actingAs($user);

        return ['/api/study/cloze-conversions/'.Str::ulid(), $input, $card];
    }
}
