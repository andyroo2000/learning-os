<?php

return [
    'model' => env('JOURNAL_MODEL', 'gpt-6.1-sol'),
    'practice_check_model' => env('JOURNAL_PRACTICE_CHECK_MODEL', 'gpt-6-luna'),
    'reasoning_effort' => env('JOURNAL_REASONING_EFFORT', 'medium'),
];
