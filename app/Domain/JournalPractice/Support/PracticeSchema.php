<?php

namespace App\Domain\JournalPractice\Support;

use App\Domain\Journal\Support\JournalCompactSchema;

final class PracticeSchema
{
    // A single line of English and kana can be displayed as plain text by every client.
    public const REINFORCEMENT_PATTERN = '^[ A-Za-z0-9ぁ-ゖァ-ヺー、。・〜～「」『』“”‘’–—….,!?()\'":-]{1,120}$';

    public static function object(array $properties): array
    {
        return ['type' => 'object', 'additionalProperties' => false, 'required' => array_keys($properties), 'properties' => $properties];
    }

    public static function text(): array
    {
        return ['type' => 'string'];
    }

    public static function list(array $items): array
    {
        return ['type' => 'array', 'items' => $items];
    }

    public static function blocks(): array
    {
        return self::list(self::object(['speaker' => self::text(), 'text' => self::text(), 'translation' => self::text()]));
    }

    public static function forStage(string $stage): array
    {
        return match ($stage) {
            'topics' => self::object(['topics' => self::list(self::object([
                'title' => self::text(), 'kind' => ['type' => 'string', 'enum' => ['correction', 'optional']],
                'reason' => self::text(), 'target' => self::text(), 'level' => self::text(),
                'sourceIndexes' => self::list(['type' => 'integer']),
                ...(config('journal.practice_starter_catalog') ? ['starterObjective' => ['type' => 'string', 'enum' => StarterObjective::choices()]] : []),
            ]))]),
            'lesson' => self::lesson(),
            'exercise' => self::object(['exercise' => self::exercise()]),
            'review' => self::object(['approved' => ['type' => 'boolean'], 'issues' => self::text()]),
            'feedback' => self::object([
                'kind' => ['type' => 'string', 'enum' => ['answer', 'clarify']],
                'correct' => ['type' => 'boolean'], 'message' => self::text(), 'examples' => self::blocks(),
                'segments' => JournalCompactSchema::definition()['properties']['segments'],
            ]),
            'message' => self::object(['message' => self::text(), 'examples' => self::blocks()]),
        };
    }

    private static function lesson(): array
    {
        return self::object([
            'teaching' => self::object(['title' => self::text(), 'explanation' => self::text(), 'examples' => [...self::blocks(), 'minItems' => 1, 'maxItems' => 2]]),
            'exercise' => self::exercise(),
        ]);
    }

    private static function exercise(): array
    {
        return self::object([
            'format' => ['type' => 'string', 'enum' => ['dialogue', 'situation', 'combine', 'transform', 'blank']],
            'instruction' => self::text(), 'blocks' => self::blocks(),
            'rubric' => self::object(['objective' => self::text(), 'modelAnswer' => self::text(),
                'reinforcement' => ['type' => 'string', 'pattern' => self::REINFORCEMENT_PATTERN],
                'alternatives' => self::list(self::text()), 'criteria' => self::list(self::text())]),
        ]);
    }
}
