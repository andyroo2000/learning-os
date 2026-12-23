<?php

namespace App\Domain\Study\ClozePilot;

use App\Domain\Study\Support\StudyCardGenerationDefaults;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class RequestClozeContextGeneration
{
    public function __construct(private readonly ClozeContextEditor $editor) {}

    // Called under the target owner's transaction. Network generation happens only in the queued job.
    public function handle(ClozePilotTarget $target, string $contextId, array $data): ClozeContextGeneration
    {
        $data['expectedVersion'] = (int) $data['expectedVersion'];
        $id = strtolower($data['id']);
        $contextId = strtolower($contextId);
        $existing = ClozeContextGeneration::query()->find($id);
        if ($existing !== null) {
            abort_unless($existing->target_id === $target->id, 404);
            $identity = [$existing->context_id, $existing->editor_version, $existing->kind];
            if ($identity !== [$contextId, $data['expectedVersion'], $data['kind']]) {
                throw new ClozePilotConflict('generation_changed', 'Use a new generation identity for different inputs.');
            }
            $existing->expire();

            return $existing;
        }
        $context = $this->editor->find($target, $contextId, $data['expectedVersion']);
        ClozeContextGeneration::query()->where('context_id', $contextId)->whereIn('status', ['queued', 'processing'])
            ->where('created_at', '<=', now()->subHours(3))
            ->update(['status' => 'failed', 'error' => 'Generation expired. Start a new request.']);
        if (ClozeContextGeneration::query()->where('context_id', $contextId)->whereIn('status', ['queued', 'processing'])->exists()) {
            throw new ClozePilotConflict('generation_pending', 'Wait for the current generation before starting another.');
        }
        $input = $this->input($context);
        $generation = new ClozeContextGeneration;
        $generation->id = $id;
        $generation->user_id = $target->user_id;
        $generation->target_id = $target->id;
        $generation->context_id = $contextId;
        $generation->editor_version = $context->editor_version;
        $generation->kind = $data['kind'];
        $generation->status = 'queued';
        $generation->input = $input;
        $generation->saveOrFail();

        return $generation;
    }

    private function input(ClozePilotContext $context): array
    {
        $input = ClozeContextContent::draft(ClozeVoiceVariant::editable($context) ?? []);
        Validator::make($input, ['sentence' => ['required', 'string', 'max:500']])->validate();
        $sentence = $input['sentence'];
        if (strip_tags($sentence) !== $sentence || str_contains($sentence, '{{')) {
            throw ValidationException::withMessages(['sentence' => 'Save the full plain-text sentence before generating.']);
        }
        $voice = $input['voice_id'] ?? StudyCardGenerationDefaults::randomVoiceId();
        $normalized = StudyCardGenerationDefaults::normalizeVoiceId($voice);
        if ($normalized === null) {
            throw ValidationException::withMessages(['voice_id' => 'Choose a supported sentence voice.']);
        }

        return [...$input, 'voice_id' => $normalized, 'random_voice' => ! isset($input['voice_id'])];
    }
}
