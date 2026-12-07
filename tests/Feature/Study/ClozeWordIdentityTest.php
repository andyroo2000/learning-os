<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Flashcards\Models\Deck;
use App\Domain\Media\Models\MediaAsset;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozePilot\ClozeWordIdentity;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClozeWordIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_competing_previews_cannot_create_two_schedules_for_the_same_word(): void
    {
        [$deck, $audio] = $this->fixture();
        $first = $this->definition($deck, $audio);
        $second = $this->definition($deck, $audio);
        $a = $this->preview($first);
        $b = $this->preview($second);
        $this->postJson($a.'/apply')->assertOk()->assertJsonPath('target.reading', 'えんきする');
        $this->postJson($b.'/apply')->assertConflict()->assertJsonPath('reason', 'word_already_converted');
        $this->postJson($a.'/apply')->assertOk();
        $this->assertDatabaseCount('cloze_pilot_targets', 1);
        $this->assertNull(Card::findOrFail($second['productionCardId'])->cloze_pilot_target_id);
    }

    public function test_normalized_duplicate_is_rejected_before_preview_while_other_readings_and_senses_are_allowed(): void
    {
        [$deck, $audio] = $this->fixture();
        $url = $this->preview($this->definition($deck, $audio));
        $this->postJson($url.'/apply')->assertOk();
        $duplicate = [...$this->definition($deck, $audio), 'label' => ' 延期する ', 'reading' => 'エンキスル', 'sense' => 'ＰＯＳＴＰＯＮＥ'];
        $this->putJson('/api/study/cloze-conversions/'.Str::ulid(), ['sameSenseConfirmed' => true, 'definition' => $duplicate])
            ->assertConflict()->assertJsonPath('reason', 'word_already_converted');
        foreach ([['reading' => 'べつのよみ'], ['sense' => 'a separate meaning']] as $change) {
            $other = $this->preview([...$this->definition($deck, $audio), ...$change]);
            $this->postJson($other.'/apply')->assertOk();
        }
        $this->assertDatabaseCount('cloze_pilot_targets', 3);
    }

    public function test_database_unique_constraint_protects_same_owner_but_allows_other_owners(): void
    {
        [$deck, $audio] = $this->fixture();
        $url = $this->preview($this->definition($deck, $audio));
        $this->postJson($url.'/apply')->assertOk();
        $first = ClozePilotTarget::firstOrFail();
        $other = $first->replicate();
        $other->user_id = User::factory()->create()->id;
        $other->production_card_id = Card::factory()->create()->id;
        $other->saveOrFail();
        $duplicate = $first->replicate();
        $duplicate->production_card_id = Card::factory()->for($deck)->create()->id;
        $this->expectException(UniqueConstraintViolationException::class);
        $duplicate->saveOrFail();
    }

    public function test_identity_normalizes_unicode_and_reading_script_without_merging_senses(): void
    {
        $this->assertSame(ClozeWordIdentity::key('ガラス', 'がらす', 'glass'), ClozeWordIdentity::key('ｶﾞﾗｽ', 'ガラス', ' GLASS '));
        $this->assertSame(ClozeWordIdentity::key('延期する', 'えんきする', 'put off'), ClozeWordIdentity::key('延 期する', 'えんきする', "put\t off"));
        $this->assertNotSame(ClozeWordIdentity::key('生', 'なま', 'raw'), ClozeWordIdentity::key('生', 'せい', 'life'));
        $this->assertNull(ClozeWordIdentity::key('旧試用', null, 'legacy pilot'));
    }

    public function test_migration_backfills_existing_words_and_round_trips(): void
    {
        [$deck, $audio] = $this->fixture();
        $url = $this->preview($this->definition($deck, $audio));
        $this->postJson($url.'/apply')->assertOk();
        $target = ClozePilotTarget::firstOrFail();
        $expected = $target->word_identity_key;
        $migration = require database_path('migrations/2026_12_07_070000_add_cloze_word_identity.php');
        $migration->down();
        DB::table('cloze_pilot_targets')->where('id', $target->id)->update(['word_reading' => 'エンキスル']);
        $migration->up();
        $this->assertSame($expected, $target->fresh()->word_identity_key);
        $this->assertSame('エンキスル', $target->fresh()->word_reading);
    }

    public function test_migration_collision_reports_target_ids_and_rolls_back_schema(): void
    {
        [$deck, $audio] = $this->fixture();
        $url = $this->preview($this->definition($deck, $audio));
        $this->postJson($url.'/apply')->assertOk();
        $first = ClozePilotTarget::firstOrFail();
        $migration = require database_path('migrations/2026_12_07_070000_add_cloze_word_identity.php');
        $migration->down();
        $duplicate = DB::table('cloze_pilot_targets')->where('id', $first->id)->first();
        $secondId = strtolower((string) Str::ulid());
        DB::table('cloze_pilot_targets')->insert([...((array) $duplicate), 'id' => $secondId,
            'production_card_id' => Card::factory()->for($deck)->create()->id]);
        try {
            $migration->up();
            $this->fail('Duplicate schedules must not be silently merged.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString($first->id, $error->getMessage());
            $this->assertStringContainsString($secondId, $error->getMessage());
            $this->assertFalse(Schema::hasColumn('cloze_pilot_targets', 'word_identity_key'));
        } finally {
            DB::table('cloze_pilot_targets')->where('id', $secondId)->delete();
            $migration->up();
        }
    }

    public function test_invalid_unicode_cannot_silently_change_identity_algorithm(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ClozeWordIdentity::key("\xff", 'よみ', 'meaning');
    }

    private function preview(array $definition): string
    {
        $url = '/api/study/cloze-conversions/'.Str::ulid();
        $this->putJson($url, ['sameSenseConfirmed' => true, 'definition' => $definition])->assertOk();

        return $url;
    }

    private function fixture(): array
    {
        Storage::fake('media');
        $user = User::factory()->create();
        $deck = Deck::factory()->for($user)->create();
        $audio = MediaAsset::factory()->for($user)->create(['disk' => 'media', 'mime_type' => 'audio/mpeg']);
        Storage::disk('media')->put($audio->path, 'full sentence fixture');
        $this->actingAs($user);

        return [$deck, $audio];
    }

    private function definition(Deck $deck, MediaAsset $audio): array
    {
        $card = Card::factory()->for($deck)->create(['card_type' => CardType::Cloze]);

        return ['targetId' => (string) Str::ulid(), 'productionCardId' => $card->id, 'recognitionCardIds' => [],
            'retireProductionCardIds' => [], 'roles' => [], 'label' => '延期する', 'reading' => 'えんきする',
            'sense' => 'postpone', 'timeZone' => 'UTC', 'contexts' => [['id' => (string) Str::ulid(), 'content' => [
                'sentence' => '試合を延期した。', 'reading' => '試合[しあい]を 延期[えんき]した。', 'blank_start' => 3, 'blank_length' => 4,
                'translation' => 'We postponed the game.', 'audio_asset_id' => $audio->id, 'audio_text' => '試合を延期した。',
            ]]]];
    }
}
