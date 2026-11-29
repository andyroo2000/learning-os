<?php

namespace App\Domain\Study\Support;

use App\Domain\Study\Results\DailyAudioScriptUnit;
use App\Support\Audio\AudioScriptUnit;
use Illuminate\Support\Collection;

final class DailyAudioVoiceRotation
{
    /**
     * Shuffle once per new track, then repeat that fixed cycle. Its distinct
     * endpoints prevent adjacent repeats even at cycle boundaries.
     *
     * @param  Collection<int, AudioScriptUnit>  $units
     * @return Collection<int, AudioScriptUnit>
     */
    public static function apply(Collection $units): Collection
    {
        $voices = StudyCardGenerationDefaults::VOICE_IDS;
        shuffle($voices);
        $index = 0;

        return $units->map(static function (AudioScriptUnit $unit) use ($voices, &$index): AudioScriptUnit {
            if (! $unit instanceof DailyAudioScriptUnit || $unit->type !== 'L2') {
                return $unit;
            }

            return DailyAudioScriptUnit::targetLanguage(
                $unit->text,
                $unit->reading,
                $unit->translation,
                $voices[$index++ % count($voices)],
                $unit->speed,
            );
        });
    }
}
