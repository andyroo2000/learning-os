<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\Actions\SaveStudyPileAction;
use App\Domain\Study\Actions\SaveStudyPileChapterAction;
use App\Domain\Study\Actions\ShowStudyBrowserNoteAction;
use App\Domain\Study\Support\CardBookSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StudyBrowserPlacementApiTest extends TestCase
{
    use RefreshDatabase;

    public static function noteIdentities(): array
    {
        return [
            'imported note' => [['source_note_id' => 1796239103283]],
            'copied note' => [['convolab_note_id' => '9e33f12d-cf38-409b-bbf1-6fddd9977576']],
            'native card' => [['source_note_id' => null]],
        ];
    }

    #[DataProvider('noteIdentities')]
    public function test_editor_receives_saved_placement_for_each_note_identity(array $identity): void
    {
        $user = $this->signIn();
        $source = $this->source($user->id);
        $card = Card::factory()->for($this->deckFor($user))->make($identity);
        CardBookSource::apply($card, $source);
        $card->learn_soon = true;
        $card->save();
        $storedAttributes = $card->fresh()->getAttributes();
        $noteId = $card->convolab_note_id ?? (string) ($card->source_note_id ?? $card->id);

        $this->getJson('/api/study/browser/'.$noteId)
            ->assertOk()
            ->assertJsonCount(1, 'cards')
            ->assertJsonPath('cards.0.syncId', $card->id)
            ->assertJsonPath('cards.0.bookSource', $source)
            ->assertJsonPath('cards.0.learnSoon', true);

        $this->assertSame($storedAttributes, $card->fresh()->getAttributes());
    }

    public function test_direct_note_lookup_retains_placement_on_each_template(): void
    {
        $user = $this->signIn();
        $source = $this->source($user->id);
        $deck = $this->deckFor($user);
        $assigned = Card::factory()->for($deck)->make(['source_note_id' => 501, 'source_template_ord' => 0]);
        CardBookSource::apply($assigned, $source);
        $assigned->learn_soon = true;
        $assigned->save();
        $uncategorized = Card::factory()->for($deck)->create([
            'source_note_id' => 501, 'source_template_ord' => 1, 'learn_soon' => false,
        ]);

        $result = app(ShowStudyBrowserNoteAction::class)->handle($user->id, '501');

        $this->assertNotNull($result);
        $this->assertCount(2, $result->cards);
        $this->assertSame($source, CardBookSource::payload($result->cards->find($assigned->id)));
        $this->assertTrue($result->cards->find($assigned->id)->learn_soon);
        $this->assertNull(CardBookSource::payload($result->cards->find($uncategorized->id)));
        $this->assertFalse($result->cards->find($uncategorized->id)->learn_soon);
    }

    public function test_book_only_assignment_preserves_nullable_fields_and_zero_position(): void
    {
        $user = $this->signIn();
        $source = [...$this->source($user->id), 'chapterId' => null, 'position' => 0, 'reference' => null];
        $card = Card::factory()->for($this->deckFor($user))->make(['learn_soon' => false]);
        CardBookSource::apply($card, $source);
        $card->save();

        $this->getJson('/api/study/browser/'.$card->id)
            ->assertOk()
            ->assertJsonPath('cards.0.bookSource', $source)
            ->assertJsonMissingPath('cards.0.learnSoon');
    }

    public function test_uncategorized_card_keeps_the_optional_placement_fields_absent(): void
    {
        $user = $this->signIn();
        $card = Card::factory()->for($this->deckFor($user))->create(['learn_soon' => false]);

        $this->getJson('/api/study/browser/'.$card->id)
            ->assertOk()
            ->assertJsonMissingPath('cards.0.bookSource')
            ->assertJsonMissingPath('cards.0.learnSoon');
    }

    private function source(int $userId): array
    {
        $pile = app(SaveStudyPileAction::class)->handle($userId, (string) Str::ulid(), [
            'title' => 'Quartet 1', 'is_active' => false,
        ]);
        $chapter = app(SaveStudyPileChapterAction::class)->handle($userId, $pile->id, (string) Str::ulid(), [
            'title' => 'Lesson 6', 'is_active' => false,
        ]);

        return ['pileId' => $pile->id, 'chapterId' => $chapter->id, 'position' => 125, 'reference' => 'p. 198'];
    }
}
