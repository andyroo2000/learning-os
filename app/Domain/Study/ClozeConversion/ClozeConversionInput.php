<?php

namespace App\Domain\Study\ClozeConversion;

use App\Domain\Study\ClozePilot\ClozeContextContent;
use App\Domain\Study\ClozePilot\ClozeContextUniqueness;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ClozeConversionInput
{
    public static function validate(array $input): array
    {
        $data = Validator::make($input, [
            'targetId' => ['required', 'ulid'], 'productionCardId' => ['required', 'ulid'],
            'recognitionCardIds' => ['present', 'array', 'max:30'], 'recognitionCardIds.*' => ['required', 'ulid', 'distinct:ignore_case'],
            'retireProductionCardIds' => ['present', 'array', 'max:30'], 'retireProductionCardIds.*' => ['required', 'ulid', 'distinct:ignore_case'],
            'label' => ['required', 'string', 'max:255'], 'reading' => ['required', 'string', 'max:255'],
            'sense' => ['required', 'string', 'max:255'], 'timeZone' => ['required', 'timezone:all'],
            'roles' => ['present', 'array', 'max:30'], 'roles.*' => ['required', 'in:audio,meaning,reading,comprehension'],
            'contexts' => ['required', 'array', 'min:1', 'max:30'],
            'contexts.*.id' => ['required', 'ulid', 'distinct:ignore_case'], 'contexts.*.content' => ['required', 'array'],
            'contexts.*.sourceCardId' => ['required_with:contexts.*.sourceRevision', 'ulid'],
            'contexts.*.sourceRevision' => ['required_with:contexts.*.sourceCardId', 'integer', 'min:0'],
        ])->validate();
        foreach (['targetId', 'productionCardId'] as $key) {
            $data[$key] = strtolower($data[$key]);
        }
        foreach (['recognitionCardIds', 'retireProductionCardIds'] as $key) {
            $data[$key] = array_map(strtolower(...), $data[$key]);
            sort($data[$key]);
        }
        $data['roles'] = array_change_key_case($data['roles'], CASE_LOWER);
        ksort($data['roles']);
        self::assertDistinctCards($data);
        $data['contexts'] = array_map(fn (array $context): array => [
            'id' => strtolower($context['id']), 'content' => ClozeContextContent::publish($context['content']),
            ...ClozeConversionSources::canonical($context),
        ], $data['contexts']);
        usort($data['contexts'], fn (array $left, array $right): int => strcmp($left['id'], $right['id']));
        ClozeContextUniqueness::assertInputs($data['contexts']);

        return $data;
    }

    public static function cardIds(array $data): array
    {
        return [$data['productionCardId'], ...$data['recognitionCardIds'], ...$data['retireProductionCardIds']];
    }

    private static function assertDistinctCards(array $data): void
    {
        $ids = self::cardIds($data);
        if (count($ids) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['cards' => 'Each card must have exactly one role.']);
        }
        if (array_diff(array_keys($data['roles']), $data['recognitionCardIds']) !== []) {
            throw ValidationException::withMessages(['roles' => 'Assign roles only to the selected recognition cards.']);
        }
    }
}
