<?php

namespace Tests\Feature\Learn;

use App\Domain\Learn\Support\LearnTutorContract;
use RuntimeException;
use Tests\TestCase;

class LearnFeedbackTest extends TestCase
{
    private function feedback(string $reading): array
    {
        return ['accepted' => false, 'message' => 'Use the plain form directly before らしい. Does that make sense?', 'segments' => [
            ['reading' => $reading, 'kind' => 'correction', 'suggestionReading' => '来[く]るらしい',
                'explanationReading' => 'Remove んだ before らしい.', 'replacementReading' => '来[く]るらしい'],
        ]];
    }

    public function test_corrections_preserve_original_text_and_never_return_a_polished_document(): void
    {
        $result = LearnTutorContract::validate('来るんだらしい', 'answer', $this->feedback('来[く]るんだらしい'));
        $this->assertSame('来るんだらしい', $result['segments'][0]['text']);
        $this->assertSame('来るらしい', $result['segments'][0]['replacement']);
        $this->assertArrayNotHasKey('correctedText', $result);
        $this->assertArrayNotHasKey('correctedReading', $result);
    }

    public function test_provider_cannot_silently_rewrite_the_original_answer(): void
    {
        $this->expectException(RuntimeException::class);
        LearnTutorContract::validate('来るんだらしい', 'answer', $this->feedback('来[く]るらしい'));
    }

    public function test_optional_style_note_can_accompany_an_accepted_answer(): void
    {
        $output = ['kind' => 'answer', 'accepted' => true, 'message' => 'The noun fits before なら.', 'segments' => [[
            'reading' => 'ゆうびんきょく', 'kind' => 'optional', 'suggestionReading' => '郵便局[ゆうびんきょく]',
            'explanationReading' => 'You can also write this in kanji.', 'replacementReading' => '郵便局[ゆうびんきょく]',
        ]]];
        $result = LearnTutorContract::validate('ゆうびんきょく', 'message', $output);
        $this->assertTrue($result['accepted']);
        $this->assertSame('optional', $result['segments'][0]['kind']);
    }

    public function test_questions_get_conversation_without_grammar_markup(): void
    {
        $result = LearnTutorContract::validate('Why?', 'clarify', $this->feedback('Why?'));
        $this->assertSame([], $result['segments']);
    }

    public function test_clarifying_explanations_require_readings_for_every_kanji(): void
    {
        $this->expectException(RuntimeException::class);
        LearnTutorContract::validate('Why?', 'clarify', ['accepted' => false, 'message' => '予定 means plan.', 'segments' => []]);
    }

    public function test_answer_explanations_require_readings_even_when_answer_annotations_are_valid(): void
    {
        $output = $this->feedback('来[く]るんだらしい');
        $output['message'] = 'Use 来る directly.';
        $this->expectException(RuntimeException::class);
        LearnTutorContract::validate('来るんだらしい', 'answer', $output);
    }

    public function test_clarifying_explanations_keep_their_readings_for_the_client(): void
    {
        $message = '予定[よてい] means plan. Does that help?';
        $result = LearnTutorContract::validate('Why?', 'clarify', ['accepted' => false, 'message' => $message, 'segments' => []]);
        $this->assertSame($message, $result['message']);
    }
}
