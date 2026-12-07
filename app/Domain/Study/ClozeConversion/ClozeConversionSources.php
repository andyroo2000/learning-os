<?php

namespace App\Domain\Study\ClozeConversion;

use App\Domain\Study\ClozePilot\ClozePilotConflict;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class ClozeConversionSources
{
    public static function canonical(array $context): array
    {
        if (! isset($context['sourceCardId'])) {
            return [];
        }

        return ['sourceCardId' => strtolower($context['sourceCardId']), 'sourceRevision' => (int) $context['sourceRevision']];
    }

    public static function assertCurrent(array $input, Collection $cards): void
    {
        foreach ($input['contexts'] as $context) {
            if (! isset($context['sourceCardId'])) {
                continue;
            }
            $card = $cards->get($context['sourceCardId']);
            if ($card === null) {
                throw ValidationException::withMessages(['contexts' => 'Choose a source card included in this conversion.']);
            }
            if ($card->content_revision !== $context['sourceRevision']) {
                throw new ClozePilotConflict('source_changed', 'The source card changed. Reload before creating a conversion preview.');
            }
        }
    }

    public static function retain(ClozePilotContext $context, array $definition): void
    {
        if (! isset($definition['sourceCardId'])) {
            return;
        }
        // The owner-locked preview verified ownership and revision. Apply rechecks
        // every selected card's raw snapshot before publishing any contexts.
        $context->draft = [...$context->draft, 'source_card_id' => $definition['sourceCardId'],
            'source_revision' => $definition['sourceRevision']];
        $context->saveOrFail();
    }
}
