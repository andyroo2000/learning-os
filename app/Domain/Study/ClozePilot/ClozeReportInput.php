<?php

namespace App\Domain\Study\ClozePilot;

use App\Support\DateTime\StrictIsoDateTime;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ClozeReportInput
{
    public static function rules(): array
    {
        return ['reportedAt' => ['required', 'string', 'max:40']];
    }

    public static function validate(array $input): array
    {
        if (is_string($input['id'] ?? null)) {
            $input['id'] = strtolower(trim($input['id']));
        }
        $data = Validator::make($input, ['id' => ['required', 'ulid'], ...self::rules()])->validate();
        $at = StrictIsoDateTime::parseMillisecondsOrNull($data['reportedAt']);
        if ($at === null) {
            throw ValidationException::withMessages(['reportedAt' => 'Use an ISO-8601 timestamp with an explicit timezone.']);
        }

        return ['id' => $data['id'], 'reportedAt' => $at->toJSON()];
    }
}
