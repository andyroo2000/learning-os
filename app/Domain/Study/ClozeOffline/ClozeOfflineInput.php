<?php

namespace App\Domain\Study\ClozeOffline;

use App\Support\DateTime\StrictIsoDateTime;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ClozeOfflineInput
{
    public static function validate(array $input): array
    {
        $data = Validator::make($input, [
            'id' => ['required', 'ulid'], 'attemptId' => ['required', 'ulid'], 'cardId' => ['required', 'ulid'],
            'contextId' => ['required_with:contextRevision', 'nullable', 'ulid'],
            'contextRevision' => ['required_with:contextId', 'nullable', 'integer', 'min:1'],
            'kind' => ['required', 'in:review,lesson,practice,preview,audio'],
            'shownAt' => ['required', 'string', 'max:40'], 'revealedAt' => ['prohibited_unless:kind,review,lesson,practice', 'required_with:rating', 'nullable', 'string', 'max:40'],
            'reviewedAt' => ['prohibited_unless:kind,review,lesson,practice', 'required_with:rating', 'nullable', 'string', 'max:40'],
            'rating' => ['required_with:reviewedAt', 'prohibited_unless:kind,review,lesson,practice', 'nullable', 'in:again,hard,good,easy'],
            'timeZone' => ['required', 'timezone:all'],
        ])->validate();

        return self::canonical($data);
    }

    private static function canonical(array $data): array
    {
        $data = ['contextId' => null, 'contextRevision' => null, 'rating' => null, ...$data];
        foreach (['id', 'attemptId', 'cardId', 'contextId'] as $key) {
            $data[$key] = isset($data[$key]) ? strtolower($data[$key]) : null;
        }
        foreach (['shownAt', 'revealedAt', 'reviewedAt'] as $key) {
            $data[$key] = self::timestamp($data[$key] ?? null, $key);
        }
        $data['contextRevision'] = isset($data['contextRevision']) ? (int) $data['contextRevision'] : null;
        ksort($data);

        return $data;
    }

    private static function timestamp(?string $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        $parsed = StrictIsoDateTime::parseMillisecondsOrNull($value);
        if ($parsed === null) {
            throw ValidationException::withMessages([$field => 'Use an ISO-8601 timestamp with an explicit timezone.']);
        }

        return $parsed->toJSON();
    }
}
