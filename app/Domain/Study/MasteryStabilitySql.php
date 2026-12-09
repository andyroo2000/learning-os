<?php

namespace App\Domain\Study;

use App\Domain\Study\Enums\StudyMasteryLevel;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

final class MasteryStabilitySql
{
    public static function expression(): string
    {
        $stability = match (DB::connection()->getDriverName()) {
            'sqlite' => "CAST(json_extract(cards.scheduler_state, '$.stability') AS REAL)",
            'pgsql' => "CAST(cards.scheduler_state->>'stability' AS DOUBLE PRECISION)",
            'mysql' => "CAST(JSON_UNQUOTE(JSON_EXTRACT(cards.scheduler_state, '$.stability')) AS DECIMAL(20, 6))",
            default => throw new UnexpectedValueException('Unsupported database driver for study mastery aggregation.'),
        };
        $hold = DB::connection()->getQueryGrammar()->wrap('cards.scheduler_state->mastery_hold');

        $apprentice = StudyMasteryLevel::Apprentice->value;

        return "CASE WHEN {$hold} = '{$apprentice}' THEN 0 ELSE {$stability} END";
    }
}
