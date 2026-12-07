<?php

namespace App\Domain\Study\ClozeIntroduction;

use App\Domain\Study\Support\StudyPileQueue;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class ClozeLessonScopeInput
{
    public static function normalize(mixed $scope): mixed
    {
        if (! is_array($scope)) {
            return $scope;
        }
        foreach (['pileId', 'cohortId'] as $key) {
            if (is_string($scope[$key] ?? null)) {
                $scope[$key] = strtolower(trim($scope[$key]));
            }
        }

        return $scope;
    }

    public static function rules(): array
    {
        return ['scope' => ['sometimes', 'array:pileId,cohortId'],
            'scope.pileId' => ['sometimes', 'string', 'prohibits:scope.cohortId', function ($attribute, $value, $fail): void {
                if (! self::pileId($value)) {
                    $fail('Choose a valid source pile.');
                }
            }], 'scope.cohortId' => ['sometimes', 'ulid', 'prohibits:scope.pileId']];
    }

    public static function validate(mixed $scope): array
    {
        $data = Validator::make(['scope' => self::normalize($scope)], self::rules())->validate();

        return $data['scope'];
    }

    private static function pileId(mixed $value): bool
    {
        return is_string($value) && (in_array($value, [StudyPileQueue::UNCATEGORIZED, StudyPileQueue::LEARN_SOON], true) || Str::isUlid($value));
    }
}
