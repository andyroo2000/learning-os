<?php

namespace App\Domain\Study\ClozePilot;

use Illuminate\Support\Collection;

final class ClozePolicyEvidence
{
    private ClozeSuccessRun $production;

    private ClozeSuccessRun $audio;

    private ClozeSuccessRun $recognition;

    private bool $everProductionReady = false;

    private bool $everListeningReady = false;

    public function __construct(private readonly ClozePilotTarget $target, private readonly Collection $contexts)
    {
        $this->production = new ClozeSuccessRun;
        $this->audio = new ClozeSuccessRun;
        $this->recognition = new ClozeSuccessRun;
    }

    public function accept(ClozePilotAttempt $attempt): void
    {
        $role = ClozePolicySettings::role($this->target, $attempt->card_id);
        if ($role === 'production') {
            $context = $this->contexts->get($attempt->context_id);
            $valid = $context !== null && $context->evidence_version === $attempt->evidence_version;
            $this->production->accept($attempt, $valid);
        } elseif (in_array($role, ['audio', 'meaning'], true)) {
            $this->recognition->accept($attempt);
            if ($role === 'audio') {
                $this->audio->accept($attempt);
            }
        }
        $ready = $this->productionReady();
        $this->everProductionReady = $this->everProductionReady || $ready;
        $this->everListeningReady = $this->everListeningReady || ($ready && $this->audio->listeningReady($this->target->production_activated_at));
    }

    private function productionReady(): bool
    {
        return $this->contexts->count() >= 2 && $this->production->productionReady();
    }

    public function state(): array
    {
        return [
            'productionSuccess' => $this->production->hasSuccess,
            'recognitionSuccess' => $this->recognition->hasSuccess,
            'diverse' => $this->production->diverse(), 'productionReady' => $this->productionReady(),
            'meaningRetirementEarned' => $this->everProductionReady,
            'audioRetirementEarned' => $this->everListeningReady,
            'usableContexts' => $this->contexts->count(), 'productionRun' => $this->production->snapshot(),
            'recognitionRun' => $this->recognition->continuation(), 'audioRun' => $this->audio->continuation(),
        ];
    }
}
