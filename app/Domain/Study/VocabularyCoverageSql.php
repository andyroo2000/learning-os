<?php

namespace App\Domain\Study;

use Illuminate\Support\Facades\DB;

final class VocabularyCoverageSql
{
    /**
     * One for a target, zero for context, null for non-study text. Pre-v7
     * links can be read without a synchronous retokenization of every card.
     */
    public static function weight(): string
    {
        $grammar = DB::connection()->getQueryGrammar();
        $role = $grammar->wrap('links.evidence->role');
        $field = $grammar->wrap('links.evidence->field');
        $token = $grammar->wrap('links.evidence->token');
        $blank = $grammar->wrap('cards.prompt_json->clozeAnswerText');

        $insideBlank = DB::connection()->getDriverName() === 'pgsql'
            ? "strpos({$blank}, {$token})"
            : "instr({$blank}, {$token})";

        return <<<SQL
            CASE
                WHEN linked.kind = 'grammar' THEN 1
                WHEN {$role} = 'context' THEN 0
                WHEN {$role} = 'tested' OR links.match_source = 'manual' THEN 1
                WHEN {$field} = 'prompt.clozeText' AND {$insideBlank} > 0 THEN
                    CASE WHEN {$token} = {$blank} THEN 1 ELSE 0 END
                WHEN {$field} NOT IN (
                    'frontText', 'backText', 'frontText.expression', 'backText.expression',
                    'prompt.cueText', 'prompt.clozeAnswerText', 'prompt.clozeDisplayText',
                    'answer.expression', 'answer.restoredText', 'answer.sentenceJp',
                    'answer.expressionReading.expression', 'answer.expressionReading.reading'
                ) THEN NULL
                WHEN {$field} = 'answer.sentenceJp' THEN 0
                WHEN cards.card_type = 'cloze' OR {$blank} IS NOT NULL THEN
                    CASE WHEN ({$field} = 'prompt.clozeAnswerText' AND links.match_method = 'exact')
                        OR {$token} = {$blank} THEN 1 ELSE 0 END
                WHEN links.match_method = 'exact' THEN 1
                ELSE 0
            END
            SQL;
    }
}
