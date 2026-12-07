<?php

namespace App\Domain\Study\ClozePilot;

use App\Support\DateTime\StrictIsoDateTime;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ClozePlaybackInput
{
    public static function rules(): array
    {
        return ['surface' => ['required', 'in:prompt,answer'], 'playedAt' => ['required', 'string', 'max:40']];
    }

    public static function validate(array $input): array
    {
        if (is_string($input['id'] ?? null)) {
            $input['id'] = strtolower(trim($input['id']));
        }
        $data = Validator::make($input, ['id' => ['required', 'ulid'], ...self::rules()])->validate();
        $at = StrictIsoDateTime::parseMillisecondsOrNull($data['playedAt']);
        if ($at === null) {
            throw ValidationException::withMessages(['playedAt' => 'Use an ISO-8601 timestamp with an explicit timezone.']);
        }

        return ['id' => $data['id'], 'surface' => $data['surface'], 'playedAt' => $at->toJSON()];
    }
}
