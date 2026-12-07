<?php

namespace App\Http\Support;

use Illuminate\Foundation\Http\FormRequest;

final class ClozeQueueRequest
{
    public static function supported(FormRequest $request): bool
    {
        $capabilities = array_map('trim', explode(',', $request->header('X-ConvoLab-Review-Capabilities', '')));

        // Offline v1 includes the frozen online attempt protocol and its card representation.
        return in_array('rotating_cloze_online_v1', $capabilities, true)
            || in_array('rotating_cloze_offline_v1', $capabilities, true);
    }

    public static function scope(FormRequest $request): array
    {
        return [
            'deckId' => $request->deckId(), 'courseId' => $request->courseId(),
            'timeZone' => $request->validated('timeZone') ?? $request->validated('time_zone'), 'pileId' => $request->validated('pileId'),
        ];
    }
}
