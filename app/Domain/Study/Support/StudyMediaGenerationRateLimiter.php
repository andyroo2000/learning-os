<?php

namespace App\Domain\Study\Support;

use App\Domain\Study\Exceptions\StudyPreviewMediaGenerationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

class StudyMediaGenerationRateLimiter
{
    public const NAME = 'study-media-generation';

    private const PER_MINUTE = 10;

    private const BACKGROUND_LIMIT = self::PER_MINUTE - 2;

    public function consume(int $userId, bool $background = false): void
    {
        $key = $this->keyFor($userId);
        $limit = $background ? self::BACKGROUND_LIMIT : self::PER_MINUTE;

        // Serialize just the check and reservation across interactive and queued callers.
        try {
            Cache::lock($key.':reservation', 10)->block(1, function () use ($key, $limit): void {
                if (RateLimiter::tooManyAttempts($key, $limit)) {
                    throw StudyPreviewMediaGenerationException::spendLimitExceeded(RateLimiter::availableIn($key));
                }
                RateLimiter::hit($key, 60);
            });
        } catch (LockTimeoutException) {
            throw StudyPreviewMediaGenerationException::spendLimitExceeded(1);
        }
    }

    public function keyFor(int $userId): string
    {
        return self::NAME.':user:'.$userId;
    }
}
