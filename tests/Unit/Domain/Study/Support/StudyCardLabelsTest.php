<?php

namespace Tests\Unit\Domain\Study\Support;

use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\Support\StudyBrowserCardDisplay;
use App\Domain\Study\Support\StudyCardListText;
use PHPUnit\Framework\TestCase;

class StudyCardLabelsTest extends TestCase
{
    public function test_a_cloze_needs_no_duplicate_expression_or_cached_mask_for_its_labels(): void
    {
        $card = $this->cloze(['clozeText' => '三年{{c1::に}}一度。三年{{c1::に}}一回。']);

        self::assertSame('三年に一度。三年に一回。', StudyBrowserCardDisplay::displayTextFor($card));
        self::assertSame('三年[...]一度。三年[...]一回。', StudyCardListText::displayText($card));
    }

    public function test_queue_uses_the_current_blank_even_with_an_outdated_mask(): void
    {
        $card = $this->cloze([
            'clozeText' => '{{c1::三年::period}}に一度。三年に一回。',
            'clozeDisplayText' => '三年[...]一度。三年に一回。',
        ]);

        self::assertSame('[...]に一度。三年に一回。', StudyCardListText::displayText($card));
    }

    public function test_imported_labels_keep_their_fallbacks_and_custom_prompt(): void
    {
        $card = $this->cloze(['clozeDisplayText' => '三年[...]一度。三年に一回。']);
        self::assertSame('三年[...]一度。三年に一回。', StudyCardListText::displayText($card));

        $card->prompt_json = ['cueText' => ' Custom ', 'clozeText' => '三年{{c1::に}}一度。三年に一回。'];
        self::assertSame('Custom', StudyBrowserCardDisplay::displayTextFor($card));
        self::assertSame('Custom', StudyCardListText::displayText($card));
    }

    public function test_legacy_types_keep_the_existing_label_priority_without_an_enum_cast(): void
    {
        $card = $this->cloze(['clozeText' => 'Legacy cue']);
        $card->setRawAttributes(['card_type' => 'legacy'] + $card->getAttributes());

        self::assertSame('Legacy cue', StudyBrowserCardDisplay::displayTextFor($card));
        self::assertSame('Legacy cue', StudyCardListText::displayText($card));
    }

    /** @param array<string, string> $prompt */
    private function cloze(array $prompt): Card
    {
        $card = new Card;
        $card->card_type = CardType::Cloze;
        $card->prompt_json = $prompt;
        $card->answer_json = ['restoredText' => '三年に一度。三年に一回。'];

        return $card;
    }
}
