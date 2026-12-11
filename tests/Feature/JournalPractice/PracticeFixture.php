<?php

namespace Tests\Feature\JournalPractice;

final class PracticeFixture
{
    public static function source(): array
    {
        return ['body' => 'おもしろいでした。', 'segments' => [[
            'text' => 'おもしろいでした', 'reading' => 'おもしろいでした', 'kind' => 'correction',
            'replacement' => 'おもしろかったです', 'replacementReading' => 'おもしろかったです',
            'explanation' => 'Use the past form of the adjective.', 'explanationReading' => 'Use the past form of the adjective.',
            'suggestion' => 'おもしろかったです', 'suggestionReading' => 'おもしろかったです',
        ], ['text' => '。', 'reading' => '。', 'kind' => 'plain']]];
    }

    public static function topics(): array
    {
        return ['topics' => [['title' => 'Past descriptions', 'kind' => 'correction', 'reason' => 'Describe how the film was.',
            'target' => 'Polite past of an i-adjective', 'level' => 'Beginner', 'sourceIndexes' => [0]]]];
    }

    public static function lesson(): array
    {
        return ['teaching' => ['title' => 'Describing the past', 'explanation' => 'Replace the final い with かった, then add です.',
            'examples' => [['speaker' => '', 'text' => 'おいしかったです。', 'translation' => 'It was delicious.']]],
            'exercise' => ['format' => 'dialogue', 'instruction' => 'Tell A that it was interesting.',
                'blocks' => [['speaker' => 'A', 'text' => 'どうでしたか。', 'translation' => 'How was it?']],
                'rubric' => ['objective' => 'Describe the film in the polite past.', 'modelAnswer' => 'おもしろかったです。',
                    'reinforcement' => 'かった shows past tense.',
                    'alternatives' => ['おもしろかったです'], 'criteria' => ['Accept natural past descriptions.']]]];
    }

    public static function feedback(string $text): array
    {
        return ['kind' => 'answer', 'correct' => true, 'message' => 'That’s right.', 'examples' => [], 'segments' => [[
            'reading' => $text, 'kind' => 'plain', 'suggestionReading' => null, 'replacementReading' => null, 'explanationReading' => null,
        ]]];
    }
}
