<?php

namespace App\Domain\Journal\Support;

use App\Domain\Journal\Enums\JournalFeedbackLevel;

final class JournalCompactSchema
{
    public static function definition(JournalFeedbackLevel $level = JournalFeedbackLevel::Balanced): array
    {
        $string = ['type' => 'string'];
        $nullable = ['type' => ['string', 'null']];

        return self::object([
            'title' => $string, 'questionReading' => $string, 'questionTranslation' => $string,
            'segments' => ['type' => 'array', 'items' => self::object([
                'reading' => $string,
                'kind' => ['type' => 'string', 'enum' => $level->segmentKinds()],
                'suggestionReading' => $nullable, 'explanationReading' => $nullable, 'replacementReading' => $nullable,
            ])],
        ]);
    }

    public static function combined(JournalFeedbackLevel $level): array
    {
        $schema = JournalClarificationSchema::definition();
        $schema['properties']['feedback'] = ['anyOf' => [self::definition($level), ['type' => 'null']]];
        $schema['required'][] = 'feedback';

        return $schema;
    }

    private static function object(array $properties): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }
}
