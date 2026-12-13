<?php

namespace App\Domain\Journal\Support;

use App\Domain\Journal\Enums\JournalFeedbackLevel;
use Illuminate\Support\Facades\File;

final class JournalGenerationPrompt
{
    public static function feedback(JournalFeedbackLevel $level): string
    {
        return self::read('feedback')."\n\n".self::guidance($level)."\n\n".self::read('compact-contract');
    }

    public static function combined(JournalFeedbackLevel $level): string
    {
        return self::read('clarification')."\n\n".self::feedback($level)."\n\n".self::read('combined-contract');
    }

    public static function cacheKey(string $purpose, JournalFeedbackLevel $level): string
    {
        return 'journal-'.$purpose.'-'.$level->value.'-v2';
    }

    private static function guidance(JournalFeedbackLevel $level): string
    {
        return match ($level) {
            JournalFeedbackLevel::Gentle => 'Gentle feedback. Only fix actual errors and wording that misstates the intended meaning. Leave every acceptable expression plain, even if another phrasing sounds more idiomatic. Never include optional suggestions or put stylistic changes in corrections or explanations.',
            JournalFeedbackLevel::Balanced => 'Balanced feedback. Fix mistakes and make restrained naturalness improvements. Offer an optional alternative only when it teaches a useful, clear distinction in this entry. Leave minor stylistic differences alone.',
            JournalFeedbackLevel::Thorough => 'Thorough feedback. Fix mistakes, then look closely for subtle differences in idiom, collocation, register, tone and flow. Check adjacent sentences for unintended repetition, especially formal or roundabout endings where a shorter everyday expression preserves the nuance. When a native speaker would likely phrase an understandable thought differently in this diary, offer that local change as optional. Explain how each phrasing sounds and why the alternative fits here. Keep natural wording plain.',
        };
    }

    private static function read(string $name): string
    {
        return File::get(resource_path('prompts/journal/'.$name.'.txt'));
    }
}
