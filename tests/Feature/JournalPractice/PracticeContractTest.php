<?php

namespace Tests\Feature\JournalPractice;

use App\Domain\JournalPractice\Support\PracticeFeedback;
use App\Domain\JournalPractice\Support\PracticeLesson;
use App\Domain\JournalPractice\Support\PracticeTopics;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PracticeContractTest extends TestCase
{
    public function test_plain_source_text_cannot_become_a_practice_mistake(): void
    {
        $topics = PracticeFixture::topics();
        $topics['topics'][0]['sourceIndexes'] = [1];
        $this->expectException(ValidationException::class);
        PracticeTopics::validate($topics, PracticeFixture::source());
    }

    public function test_optional_improvements_cannot_be_relabeled_as_errors(): void
    {
        $source = PracticeFixture::source();
        $source['segments'][0]['kind'] = 'optional';
        $this->expectException(ValidationException::class);
        PracticeTopics::validate(PracticeFixture::topics(), $source);
    }

    public function test_optional_topics_and_empty_lists_are_supported(): void
    {
        $source = PracticeFixture::source();
        $source['segments'][0]['kind'] = 'optional';
        $topics = PracticeFixture::topics();
        $topics['topics'][0]['kind'] = 'optional';
        $this->assertSame('optional', PracticeTopics::validate($topics, $source)[0]['kind']);
        $this->assertSame([], PracticeTopics::validate(['topics' => []], $source));
    }

    public function test_missing_readings_in_japanese_inside_english_explanation_are_rejected(): void
    {
        $lesson = PracticeFixture::lesson();
        $lesson['teaching']['explanation'] = 'Use 映画 here.';
        $this->expectException(\RuntimeException::class);
        PracticeLesson::validate($lesson);
    }

    public function test_highlights_cannot_rewrite_the_learners_original_answer(): void
    {
        $feedback = PracticeFixture::feedback('おもしろかったです。');
        $this->expectException(\RuntimeException::class);
        PracticeFeedback::validate($feedback, 'おもしろいでした。', true);
    }

    public function test_clarification_has_no_corrections_and_does_not_count_as_correct(): void
    {
        $feedback = [...PracticeFixture::feedback('why?'), 'kind' => 'clarify'];
        $result = PracticeFeedback::validate($feedback, 'why?', true);
        $this->assertSame([], $result['segments']);
        $this->assertFalse($result['correct']);
    }

    public function test_deletion_highlight_preserves_the_answer_and_the_tutors_feedback(): void
    {
        $output = PracticeFixture::feedback('そこへへ');
        $output['correct'] = false;
        $output['message'] = 'Use the particle once.';
        $output['examples'] = [['speaker' => '', 'text' => 'そこへ', 'translation' => 'To that place.']];
        $output['segments'][0]['reading'] = 'そこへ';
        $output['segments'][] = ['reading' => 'へ', 'kind' => 'correction', 'suggestionReading' => '',
            'replacementReading' => '', 'explanationReading' => 'The particle is repeated.'];
        $result = PracticeFeedback::validate($output, 'そこへへ', true);
        $this->assertSame('そこへへ', implode('', array_column($result['segments'], 'text')));
        $this->assertSame('', $result['segments'][1]['replacement']);
        $this->assertSame('Omit this text.', $result['segments'][1]['suggestion']);
        $this->assertSame($output['examples'], $result['examples']);
        $this->assertSame($output['message'], $result['message']);
        $this->assertFalse($result['correct']);
    }
}
