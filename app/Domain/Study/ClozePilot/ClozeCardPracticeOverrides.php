<?php

namespace App\Domain\Study\ClozePilot;

use Illuminate\Support\Facades\Validator;

final class ClozeCardPracticeOverrides
{
    public static function normalize(mixed $ids): mixed
    {
        if (! is_array($ids)) {
            return $ids;
        }
        $ids = array_map(fn ($id) => is_string($id) ? strtolower(trim($id)) : $id, $ids);
        sort($ids);

        return $ids;
    }

    public static function validate(mixed $ids): void
    {
        Validator::make(['settings' => ['keepCardIds' => $ids]], [
            'settings.keepCardIds' => ['present', 'array', 'max:100'],
            'settings.keepCardIds.*' => ['required', 'ulid', 'distinct:ignore_case'],
        ])->validate();
    }
}
