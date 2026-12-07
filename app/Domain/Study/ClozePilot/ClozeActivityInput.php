<?php

namespace App\Domain\Study\ClozePilot;

use App\Support\DateTime\StrictIsoDateTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ClozeActivityInput
{
    public static function rules(): array
    {
        return ['kind' => ['required', 'in:preview,audio,practice'], 'cardId' => ['sometimes', 'ulid'],
            'contextId' => ['sometimes', 'nullable', 'ulid'],
            'occurredAt' => ['sometimes', 'prohibited_if:kind,practice', 'required', 'string', 'max:40']];
    }

    public static function validate(array $input): array
    {
        foreach (['cardId', 'contextId'] as $key) {
            if (is_string($input[$key] ?? null)) {
                $input[$key] = strtolower(trim($input[$key]));
            }
        }
        $data = Validator::make($input, self::rules())->validate();
        if (isset($data['occurredAt'])) {
            $data['occurredAt'] = self::timestamp($data['occurredAt']);
        }

        return $data;
    }

    private static function timestamp(string $value): string
    {
        $at = StrictIsoDateTime::parseMillisecondsOrNull($value);
        if ($at === null) {
            throw ValidationException::withMessages(['occurredAt' => 'Use an ISO-8601 timestamp with an explicit timezone.']);
        }

        return $at->toJSON();
    }

    public static function assertWindow(array $input): void
    {
        if (! isset($input['occurredAt'])) {
            return;
        }
        $at = Carbon::parse($input['occurredAt']);
        if ($at->lt(now()->subDays(5)) || $at->gt(now()->addSeconds(30))) {
            throw new ClozePilotConflict('activity_expired', 'Record authoring exposures within five days of viewing or playing the example.');
        }
    }

    public static function identity(array $input): string
    {
        $values = [$input['kind'], strtolower($input['cardId']), strtolower($input['contextId'] ?? '')];
        // Preserve existing identities for clients that use server-time activities.
        if (isset($input['occurredAt'])) {
            $values[] = $input['occurredAt'];
        }

        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }
}
