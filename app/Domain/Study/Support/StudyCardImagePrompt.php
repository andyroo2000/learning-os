<?php

namespace App\Domain\Study\Support;

use App\Domain\Media\Models\MediaAsset;
use App\Support\Identifiers\CanonicalUlid;
use Illuminate\Support\Str;

final class StudyCardImagePrompt
{
    private function __construct() {}

    /**
     * Only a usable, owned image can replace required prompt text. Keep the legacy
     * front_text column nonempty without putting the answer into a visible cue.
     *
     * @param  array<string, mixed>  $prompt
     */
    public static function fallbackText(int $userId, array $prompt): ?string
    {
        $image = $prompt['cueImage'] ?? null;
        if (! is_array($image) || ($image['mediaKind'] ?? null) !== 'image') {
            return null;
        }

        $id = $image['id'] ?? null;
        if (! is_string($id) || ! Str::isUlid($id)) {
            return null;
        }

        if (! self::matchesMediaRoute($image['url'] ?? null, $id)) {
            return null;
        }

        $owned = MediaAsset::query()
            ->whereKey(CanonicalUlid::normalize($id))
            ->where('user_id', $userId)
            ->where('disk', MediaAsset::DISK_MEDIA)
            ->where('mime_type', 'like', 'image/%')
            ->exists();

        return $owned ? '[Image]' : null;
    }

    private static function matchesMediaRoute(mixed $url, string $id): bool
    {
        if (! is_string($url)) {
            return false;
        }

        $segment = '(?i:'.$id.')'; // Only the validated ULID is case-insensitive.

        return preg_match("~\\A/api/(?:study/media/{$segment}|media-assets/{$segment}/content)\\z~", $url) === 1;
    }
}
