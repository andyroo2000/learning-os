<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Flashcards\Enums\CardType;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Flashcards\Sync\CardSyncPayload;
use App\Domain\Sync\Actions\RecordSyncFeedEntryAction;
use App\Domain\Sync\Data\RecordSyncFeedEntryData;
use Illuminate\Validation\ValidationException;

final class PublishClozeContext
{
    public function handle(ClozePilotTarget $target, ClozePilotContext $context, array $input): ClozePilotContext
    {
        $source = ($input['retireSource'] ?? false) ? $this->source($target, $context, $input) : null;
        $published = app(ClozeContextEditor::class)->publish($target, $context);
        if ($source !== null) {
            $this->retire($target, $source);
        }

        return $published;
    }

    private function source(ClozePilotTarget $target, ClozePilotContext $context, array $input): Card
    {
        if ($target->policy_version !== (int) $input['expectedPolicyVersion']) {
            throw new ClozePilotConflict('policy_changed', 'Learning settings changed. Reload before retiring the source.');
        }
        $draft = $context->draft ?? [];
        $source = Card::query()->ownedByActiveDeck($target->user_id)
            ->where('cards.id', $draft['source_card_id'] ?? '')->lockForUpdate()->firstOrFail();
        if ($source->content_revision !== ($draft['source_revision'] ?? null)) {
            throw new ClozePilotConflict('source_changed', 'The copied source changed. Copy its latest version before retiring it.');
        }
        $this->assertRetirable($target, $source);
        if ($source->variant_group_id !== null) {
            throw ValidationException::withMessages(['retireSource' => 'Convert the complete existing learning path before retiring one of its stages.']);
        }

        return $source;
    }

    private function assertRetirable(ClozePilotTarget $target, Card $source): void
    {
        if ($source->card_type !== CardType::Cloze) {
            throw ValidationException::withMessages(['retireSource' => 'Retire only a duplicate cloze, never a recognition exercise.']);
        }
        if ($source->id === $target->production_card_id) {
            throw ValidationException::withMessages(['retireSource' => 'The production anchor cannot retire itself.']);
        }
        if (! in_array($source->cloze_pilot_target_id, [null, $target->id], true)) {
            throw ValidationException::withMessages(['retireSource' => 'This source already belongs to another word.']);
        }
    }

    private function retire(ClozePilotTarget $target, Card $source): void
    {
        $settings = ClozePolicySettings::forTarget($target);
        $settings['roles'][$source->id] = 'duplicate_production';
        $settings['keepCardIds'] = array_values(array_diff($settings['keepCardIds'], [$source->id]));
        $target->policy_settings = ClozePolicySettings::normalize($settings);
        $target->policy_version++;
        $target->saveOrFail();
        // Feature suppression owns retirement; retain manual status, FSRS, history,
        // source activation and cohort membership so keeping practice is reversible.
        $source->cloze_pilot_target_id = $target->id;
        $source->saveOrFail();
        app(RecordSyncFeedEntryAction::class)->handle(RecordSyncFeedEntryData::fromInput(
            userId: $target->user_id, domain: CardSyncPayload::DOMAIN, resourceType: CardSyncPayload::RESOURCE_TYPE,
            resourceId: $source->id, operation: 'update', payload: CardSyncPayload::fromCard($source),
        ));
    }
}
