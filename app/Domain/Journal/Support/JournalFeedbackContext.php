<?php

namespace App\Domain\Journal\Support;

use App\Domain\Journal\Enums\JournalAnalysisStatus;
use App\Domain\Journal\Enums\JournalFeedbackLevel;
use App\Domain\Journal\Models\JournalAnalysis;
use App\Domain\Journal\Models\JournalEntry;
use Illuminate\Support\Facades\DB;

final class JournalFeedbackContext
{
    public static function forEntry(JournalEntry $entry): array
    {
        $level = JournalFeedbackLevel::resolve(DB::table('journal_tutor_preferences')
            ->where('user_id', $entry->user_id)->value('feedback_level'));

        // Preserve the default context for already prepared Balanced feedback without history.
        return array_filter([
            'feedbackLevel' => $level === JournalFeedbackLevel::Balanced ? null : $level->value,
            'recentWriting' => self::recentWriting($entry),
        ]);
    }

    private static function recentWriting(JournalEntry $entry): ?array
    {
        // Only use submitted originals from other diaries. Never send their text or the tutor's rewrites.
        $source = JournalAnalysis::query()->select('source_body')->whereColumn('entry_id', 'journal_entries.id')
            ->where('status', JournalAnalysisStatus::Ready)->orderByDesc('source_version')->limit(1);
        $samples = JournalEntry::query()->where('user_id', $entry->user_id)->whereNull('root_entry_id')
            ->whereKeyNot($entry->root_entry_id ?? $entry->id)->orderByDesc('entry_date')->orderByDesc('id')
            ->whereExists($source->toBase())->selectSub($source, 'original')->limit(3)->get()->pluck('original');

        if ($samples->isEmpty()) {
            return null;
        }

        $writing = $samples->implode("\n");

        return [
            'entries' => $samples->count(),
            'characters' => mb_strlen(preg_replace('/\s+/u', '', $writing)),
            'sentences' => count(preg_split('/[。！？!?\n]+/u', $writing, flags: PREG_SPLIT_NO_EMPTY)),
            'kanji' => preg_match_all('/\p{sc=Han}/u', $writing),
        ];
    }
}
