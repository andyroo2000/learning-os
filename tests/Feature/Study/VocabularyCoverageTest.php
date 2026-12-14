<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Flashcards\Models\Deck;
use App\Domain\Japanese\Contracts\JapaneseTokenizer;
use App\Domain\Study\Actions\GetJlptMasteryAction;
use App\Domain\Study\Actions\MatchLearningConceptsForCardAction;
use App\Domain\Study\Enums\LearningConceptMatchSource;
use App\Http\Resources\Study\StudyOverviewCompatibilityResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class VocabularyCoverageTest extends TestCase
{
    use RefreshDatabase;

    public function test_context_and_a_new_cloze_do_not_combine_into_guru_credit(): void
    {
        $this->stubTokens();
        $deck = Deck::factory()->create();
        $sentence = Card::factory()->for($deck)->create([
            'front_text' => '会社で本を読む。',
            'study_status' => CardStudyStatus::Review,
            'scheduler_state' => ['stability' => 10],
            'answer_json' => ['notes' => '学生', 'answerAudioTextOverride' => '学生'],
        ]);
        $this->match($sentence);
        $this->assertCoverage($deck, 0, 3, 0);
        $blank = Card::factory()->for($deck)->create([
            'card_type' => CardType::Cloze,
            'prompt_json' => ['clozeAnswerText' => '本', 'clozeHint' => '学生'],
            'answer_json' => ['restoredText' => '会社で本を読む。'],
        ]);
        $this->match($blank);
        $this->assertCoverage($deck, 1, 2, 0);
        $blank->forceFill(['study_status' => CardStudyStatus::Review, 'scheduler_state' => ['stability' => 7]])->save();
        $this->assertCoverage($deck, 1, 2, 1);
        $blank->forceFill(['variant_status' => 'locked'])->save();
        $this->assertCoverage($deck, 0, 3, 0);
    }

    public function test_the_currency_counter_is_not_the_word_for_origin_even_after_rematching(): void
    {
        $this->stubTokens();
        $card = Card::factory()->create([
            'card_type' => CardType::Cloze,
            'front_text' => '値段は[...]です。',
            'back_text' => '値段は十元です。',
            'prompt_json' => ['clozeAnswerText' => '十元'],
            'answer_json' => ['expressionReading' => '値段[ねだん]は十元[じゅうげん]です。', 'notes' => '元'],
        ]);
        $this->match($card);
        $this->assertDatabaseMissing('card_learning_concepts', ['card_id' => $card->id, 'concept_id' => 'n3-vocab-2219590-16a161d1']);
        $card->forceFill(['card_type' => CardType::Recognition, 'front_text' => '値段は十元です。', 'prompt_json' => []])->save();
        $this->match($card);
        $this->assertDatabaseMissing('card_learning_concepts', ['card_id' => $card->id, 'concept_id' => 'n3-vocab-2219590-16a161d1']);
    }

    public function test_legacy_evidence_distinguishes_the_answer_from_sentence_tokens_and_notes(): void
    {
        $deck = Deck::factory()->create();
        $card = Card::factory()->for($deck)->create([
            'card_type' => CardType::Cloze,
            'prompt_json' => ['clozeAnswerText' => '本'],
            'study_status' => CardStudyStatus::Review,
            'scheduler_state' => ['stability' => 10],
        ]);
        $this->link($card, 'n5-vocab-1522150-0e8f798d', ['field' => 'backText', 'token' => '本']);
        $this->link($card, 'n5-vocab-1198550-2120ff50', ['field' => 'frontText', 'token' => '会社']);
        $this->link($card, 'n5-vocab-1206900-452102ad', ['field' => 'answer.notes', 'token' => '学生']);
        $this->assertCoverage($deck, 1, 1, 1);
    }

    public function test_a_reviewed_target_is_preserved_when_it_also_occurs_as_context(): void
    {
        $this->stubTokens();
        $deck = Deck::factory()->create();
        $card = Card::factory()->for($deck)->create(['front_text' => '会社で本を読む。']);
        $this->link($card, 'n5-vocab-1198550-2120ff50', ['role' => 'tested'], 'manual');
        $this->match($card);
        $this->match($card);
        $this->assertCoverage($deck, 1, 2, 0);
        $this->assertDatabaseHas('card_learning_concepts', [
            'card_id' => $card->id, 'concept_id' => 'n5-vocab-1198550-2120ff50', 'match_source' => 'manual',
        ]);
    }

    public function test_a_manual_spelling_prevents_duplicate_credit_for_the_same_entry_at_another_level(): void
    {
        $this->stubTokens();
        $card = Card::factory()->create([
            'card_type' => CardType::Cloze,
            'prompt_json' => ['clozeAnswerText' => '素敵'],
            'answer_json' => ['expressionReading' => '素敵[すてき]な家[いえ]です。'],
        ]);
        $this->match($card);
        $alternate = ['card_id' => $card->id, 'concept_id' => 'n1-vocab-1397350-eaaecc1e'];
        $this->assertDatabaseHas('card_learning_concepts', $alternate);
        $this->link($card, 'n3-vocab-1397350-5234d1a8', ['role' => 'tested'], 'manual');
        $this->match($card);
        $this->assertDatabaseMissing('card_learning_concepts', $alternate);
        $this->assertDatabaseHas('card_learning_concepts', [
            'card_id' => $card->id, 'concept_id' => 'n3-vocab-1397350-5234d1a8', 'match_source' => 'manual',
        ]);
    }

    public function test_a_word_card_tests_the_headword_but_only_exposes_its_example(): void
    {
        $this->stubTokens();
        $deck = Deck::factory()->create();
        $card = Card::factory()->for($deck)->create([
            'front_text' => '会社[かいしゃ]',
            'answer_json' => ['sentenceJp' => '会社で本を読む。'],
            'study_status' => CardStudyStatus::Review,
            'scheduler_state' => ['stability' => 8],
        ]);
        $this->match($card);
        $this->assertCoverage($deck, 1, 2, 1);
    }

    public function test_an_inflected_verb_does_not_supply_a_context_match_for_an_unrelated_stem(): void
    {
        $tokenizer = $this->createStub(JapaneseTokenizer::class);
        $tokenizer->method('hadFailure')->willReturn(false);
        $tokenizer->method('tokenize')->willReturn([[
            ['surface' => 'あっ', 'base' => 'ある', 'partOfSpeech' => '動詞'],
            ['surface' => 'た', 'base' => 'た', 'partOfSpeech' => '助動詞'],
        ]]);
        $this->app->instance(JapaneseTokenizer::class, $tokenizer);
        $card = Card::factory()->create(['front_text' => 'あった。']);
        $this->match($card);
        $this->assertDatabaseMissing('card_learning_concepts', [
            'card_id' => $card->id, 'concept_id' => 'n3-vocab-2394370-67404f05',
        ]);
    }

    private function link(Card $card, string $id, array $evidence, string $source = 'backfill'): void
    {
        DB::table('card_learning_concepts')->insert([
            'card_id' => $card->id,
            'concept_id' => $id,
            'match_source' => $source,
            'match_method' => $source === 'manual' ? 'manual' : 'token',
            'confidence' => 1,
            'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function assertCoverage(Deck $deck, int $tested, int $context, int $known): void
    {
        $mastery = app(GetJlptMasteryAction::class)->handle($deck->user_id, deckId: $deck->id);
        $vocabulary = $mastery['N5']['vocabulary'];
        $this->assertSame($tested, $vocabulary['tested']);
        $this->assertSame($context, $vocabulary['context_only']);
        $this->assertSame($tested + $context, $vocabulary['matched']);
        $this->assertSame($vocabulary['matched'], $vocabulary['covered']);
        $this->assertSame($known, $vocabulary['known_from_cards']);
        $this->assertSame($known, $vocabulary['known']);
        $resource = new StudyOverviewCompatibilityResource(['jlpt_mastery' => $mastery]);
        $level = $resource->toArray(Request::create('/'))['jlptMastery']['N5'];
        $this->assertSame($tested, $level['vocabulary']['tested']);
        $this->assertSame($context, $level['vocabulary']['contextOnly']);
        $this->assertArrayNotHasKey('tested', $level['grammar']);
        $this->assertArrayNotHasKey('contextOnly', $level['grammar']);
    }

    private function match(Card $card): void
    {
        app(MatchLearningConceptsForCardAction::class)->handle($card, LearningConceptMatchSource::Backfill);
    }

    private function stubTokens(): void
    {
        $tokenizer = $this->createStub(JapaneseTokenizer::class);
        $tokenizer->method('hadFailure')->willReturn(false);
        $tokenizer->method('tokenize')->willReturnCallback(fn (array $texts): array => array_map(function ($text) {
            preg_match_all('/本|会社|読む|学生|十|元/u', $text, $words);

            return array_map(fn ($word) => ['surface' => $word, 'base' => $word], $words[0]);
        }, $texts));
        $this->app->instance(JapaneseTokenizer::class, $tokenizer);
    }
}
