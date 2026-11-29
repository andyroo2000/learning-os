<?php

namespace App\Domain\JournalPractice\Support;

use App\Domain\Journal\Support\JournalCompactFeedback;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class PracticeFeedback
{
    public static function validate(array $output, string $text, bool $answer): array
    {
        $rules = ['message' => ['required', 'string', 'max:6000'], ...PracticeReadings::blockRules('examples')];
        if ($answer) {
            $rules += ['kind' => ['required', 'in:answer,clarify'], 'correct' => ['required', 'boolean'], 'segments' => ['present', 'array', 'max:100']];
        }
        $data = Validator::make($output, $rules)->validate();
        PracticeReadings::validate($data['message']);
        PracticeReadings::blocks($data['examples']);
        if (! $answer || $data['kind'] === 'clarify') {
            return ['kind' => 'clarify', 'correct' => false, 'segments' => [], ...array_intersect_key($data, array_flip(['message', 'examples']))];
        }
        $feedback = JournalCompactFeedback::validated($text, ['title' => 'Practice feedback',
            'questionReading' => 'どうですか。', 'questionTranslation' => 'How is it?', 'segments' => array_map(self::describeDeletion(...), $data['segments'])]);
        if ($data['correct'] && collect($feedback['segments'])->contains('kind', 'correction')) {
            throw ValidationException::withMessages(['correct' => 'A correct answer cannot contain required corrections.']);
        }
        $data['segments'] = $feedback['segments'];

        return $data;
    }

    // An empty replacement is the edit itself. The separate, learner-facing suggestion needs a label.
    private static function describeDeletion(mixed $segment): mixed
    {
        $isDeletion = in_array($segment['kind'] ?? null, ['correction', 'optional'], true)
            && ($segment['replacementReading'] ?? null) === '';
        if ($isDeletion && ($segment['suggestionReading'] ?? null) === '') {
            $segment['suggestionReading'] = 'Omit this text.';
        }

        return $segment;
    }
}
