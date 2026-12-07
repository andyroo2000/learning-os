<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Study\Support\StudyRubyText;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ClozePilotDefinition
{
    public static function validate(array $input): array
    {
        $data = Validator::make($input, [
            'id' => ['required', 'string', 'ulid'],
            'production_card_id' => ['required', 'string', 'ulid'],
            'recognition_card_ids' => ['present', 'array', 'max:5'],
            'recognition_card_ids.*' => ['required', 'string', 'ulid', 'distinct:ignore_case'],
            'label' => ['required', 'string', 'max:255'],
            'sense' => ['required', 'string', 'max:255'],
            'time_zone' => ['required', 'string', 'timezone:all'],
            'contexts' => ['required', 'array', 'size:3'],
            'contexts.*' => ['required', 'array'],
            'contexts.*.id' => ['required', 'string', 'ulid', 'distinct:ignore_case'],
            'contexts.*.cloze_text' => ['required', 'string', 'max:500', 'distinct'],
            'contexts.*.reading' => ['required', 'string', 'max:1000'],
            'contexts.*.translation' => ['required', 'string', 'max:1000'],
            'contexts.*.audio_asset_id' => ['required', 'string', 'ulid'],
            'contexts.*.audio_text' => ['required', 'string', 'max:500'],
        ])->validate();
        $data['id'] = strtolower($data['id']);
        $data['production_card_id'] = strtolower($data['production_card_id']);
        $data['recognition_card_ids'] = array_map(strtolower(...), $data['recognition_card_ids']);
        $data['contexts'] = array_map(self::context(...), $data['contexts']);

        return $data;
    }

    private static function isPlainSentence(string $sentence): bool
    {
        return ! str_contains($sentence, '{{') && strip_tags($sentence) === $sentence;
    }

    private static function context(array $context): array
    {
        $cloze = $context['cloze_text'];
        $count = preg_match_all('/\{\{c1::([^{}:]+)\}\}/u', $cloze, $matches);
        $plain = preg_replace('/\{\{c1::([^{}:]+)\}\}/u', '$1', $cloze);
        if ($count !== 1 || ! self::isPlainSentence($plain)) {
            throw ValidationException::withMessages(['contexts' => 'Each context needs exactly one c1 blank and plain text.']);
        }
        $reading = StudyRubyText::withoutWhitespace(StudyRubyText::rubyPlainText($context['reading']));
        if ($reading !== StudyRubyText::withoutWhitespace($plain) || $context['audio_text'] !== $plain) {
            throw ValidationException::withMessages(['contexts' => 'Furigana and the verified full-sentence audio must match the restored sentence.']);
        }

        return [
            ...$context, 'id' => strtolower($context['id']),
            'audio_asset_id' => strtolower($context['audio_asset_id']),
            'sentence' => $plain, 'answer_text' => $matches[1][0],
        ];
    }
}
