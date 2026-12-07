<?php

namespace App\Domain\Study\ClozeOffline;

final class ClozeScheduleValue
{
    public static function same(mixed $left, mixed $right): bool
    {
        return json_encode(self::ordered($left), JSON_THROW_ON_ERROR) === json_encode(self::ordered($right), JSON_THROW_ON_ERROR);
    }

    private static function ordered(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::ordered(...), $value);
    }
}
