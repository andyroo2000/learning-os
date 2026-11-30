<?php

return [
    'jev_style' => env('JEV_AUDIO_STYLE_PILOT', false),
    'jev_cues' => env('JEV_AUDIO_CUE_PILOT', false),
    'disk' => env('DAILY_AUDIO_DISK', 'media'),
    'l1_voice_id' => env(
        'DAILY_AUDIO_L1_VOICE_ID',
        'fishaudio:e3cd384158934cc9a01029cd7d278634',
    ),
    'l2_voice_id' => env(
        'DAILY_AUDIO_L2_VOICE_ID',
        'fishaudio:abb4362e736f40b7b5716f4fafcafa9f',
    ),
    'dialogue_speaker_a_voice_id' => env(
        'DAILY_AUDIO_DIALOGUE_SPEAKER_A_VOICE_ID',
        'fishaudio:abb4362e736f40b7b5716f4fafcafa9f',
    ),
    'dialogue_speaker_b_voice_id' => env(
        'DAILY_AUDIO_DIALOGUE_SPEAKER_B_VOICE_ID',
        'fishaudio:875668667eb94c20b09856b971d9ca2f',
    ),
];
