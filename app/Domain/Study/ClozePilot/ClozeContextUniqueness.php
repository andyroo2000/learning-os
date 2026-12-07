<?php

namespace App\Domain\Study\ClozePilot;

use Illuminate\Validation\ValidationException;

final class ClozeContextUniqueness
{
    public static function assertDistinct(ClozePilotContext $context, array $content): void
    {
        $siblings = ClozePilotContext::query()->where('target_id', $context->target_id)
            ->where('id', '!=', $context->id)->whereNull('disabled_at')->get();
        $sentence = self::sentence($content);
        foreach ($siblings as $sibling) {
            $published = ClozeContextContent::published($sibling);
            if ($published !== null && self::sentence($published) === $sentence) {
                throw ValidationException::withMessages(['sentence' => 'This sentence already has an enabled example for this word. Edit that example or choose a different sentence.']);
            }
        }
    }

    public static function assertInputs(array $contexts): void
    {
        $sentences = array_map(fn (array $context): string => self::sentence($context['content']), $contexts);
        if (count($sentences) !== count(array_unique($sentences))) {
            throw ValidationException::withMessages(['contexts' => 'Choose distinct sentences for this word.']);
        }
    }

    private static function sentence(array $content): string
    {
        return preg_replace('/\s+/u', '', $content['sentence']);
    }
}
