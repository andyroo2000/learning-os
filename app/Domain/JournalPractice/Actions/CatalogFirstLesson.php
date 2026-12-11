<?php

namespace App\Domain\JournalPractice\Actions;

use App\Domain\JournalPractice\Models\PracticeOperation;
use App\Domain\JournalPractice\Support\PracticeLesson;
use App\Domain\JournalPractice\Support\PracticeState;
use App\Domain\JournalPractice\Support\StarterObjective;
use Exception;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class CatalogFirstLesson
{
    public static function forOperation(PracticeOperation $operation): ?array
    {
        if (! config('journal.practice_starter_catalog') || ! self::firstDraft($operation)) {
            return null;
        }
        $session = $operation->session;
        $topic = PracticeState::topic($session->state);
        $source = $session->source;
        $objective = StarterObjective::fromTopic($topic, $source['segments']);
        if ($objective === null || PracticeStarter::previousSelection($session, $operation)) {
            return null;
        }
        try {
            $file = File::json(resource_path('journal-practice/starters/'.$objective->value.'.json'), JSON_THROW_ON_ERROR);
            $lesson = PracticeLesson::validate(is_array($file) ? $file : []);
        } catch (Exception $error) {
            Log::warning('Journal Practice starter asset unavailable', ['objective' => $objective->value, 'exception' => $error::class]);

            return null;
        }

        return self::repeatsSource($lesson, $source['segments']) ? null : $lesson;
    }

    private static function firstDraft(PracticeOperation $operation): bool
    {
        return $operation->stage === 'lesson' && ($operation->input['action'] ?? null) === 'select'
            && $operation->draft === null && $operation->attempt === 1;
    }

    private static function repeatsSource(array $lesson, array $segments): bool
    {
        $rubric = $lesson['exercise']['rubric'];
        $sentences = [$rubric['modelAnswer'], ...$rubric['alternatives'], ...array_column($lesson['teaching']['examples'], 'text')];
        $needles = array_merge(...array_map(self::spellings(...), $sentences));
        $original = implode('', array_map(fn ($s) => $s['reading'] ?? $s['text'], $segments));
        $corrected = implode('', array_map(fn ($s) => $s['replacementReading'] ?? $s['replacement'] ?? $s['reading'] ?? $s['text'], $segments));

        return collect([$original, $corrected])->flatMap(self::spellings(...))->contains(fn ($source) => Str::contains($source, $needles));
    }

    private static function spellings(string $reading): array
    {
        $annotation = '/([\p{sc=Han}々〆]+)\[([ぁ-ゖァ-ヺー]+)\]/u';
        $hiragana = mb_convert_kana($reading, 'c');

        return array_map(fn ($group) => preg_replace('/[\p{P}\s]+/u', '', preg_replace($annotation, $group, $hiragana)), ['$1', '$2']);
    }
}
