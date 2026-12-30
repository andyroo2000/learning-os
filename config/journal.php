<?php

return [
    'generation_paused' => env('JOURNAL_GENERATION_PAUSED', false),
    'invitations_paused' => env('JOURNAL_INVITATIONS_PAUSED', false),
    'model' => env('JOURNAL_MODEL', 'gpt-6.1-sol'),
    'jev_model' => 'jev-1.14.0',
    'jev_endpoint' => 'https://api.typesafe.ai/v1/systemone',
    'jev_cutoff' => 0.87,
    'jev_key' => env('JOURNAL_JEV_API_KEY'),
    'practice_starter_enabled' => env('JOURNAL_PRACTICE_STARTER_ENABLED', true),
    'practice_starter_catalog' => env('JOURNAL_PRACTICE_STARTER_CATALOG', true),
    'practice_fast_feedback' => env('JOURNAL_PRACTICE_FAST_FEEDBACK', true),
    'practice_fast_model' => env('JOURNAL_PRACTICE_FAST_MODEL', 'gpt-6-luna'),
    'practice_check_model' => env('JOURNAL_PRACTICE_CHECK_MODEL', 'gpt-6-luna'),
    'reasoning_effort' => env('JOURNAL_REASONING_EFFORT', 'medium'),
];
