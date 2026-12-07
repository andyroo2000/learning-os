<?php

namespace App\Domain\Study\Support;

use App\Support\RateLimiting\RateLimitKey;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;

final class ClozeContextGenerationRateLimiter
{
    public const NAME = 'cloze-context-generation';

    public function limit(Request $request): Limit
    {
        return Limit::perMinute(30)->by(RateLimitKey::scopedUserOrNetwork(
            self::NAME, $request->user()?->getAuthIdentifier(), $request->ip(),
        ));
    }
}
