<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Study\ClozePilot\ClozePilotAvailabilitySnapshot;
use App\Domain\Study\ClozePilot\ClozePolicyEligibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozePolicyGoldenTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_policy_reasons_match_shared_vectors(): void
    {
        ['target' => $target, 'production' => $production, 'recognition' => $recognition] = $this->pilot();
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/cloze-policy-v1.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($fixture['cases'] as $case) {
            $production->forceFill(['study_status' => $case['productionActive'] ? CardStudyStatus::New : CardStudyStatus::Suspended])->saveOrFail();
            $card = $case['role'] === 'production' ? $production : $recognition;
            $card->introduced_at = $case['introduced'] ? now() : null;
            $target->policy_settings = [...$case['policy'], 'roles' => [$recognition->id => $case['role']],
                'keepCardIds' => $case['keep'] ? [$recognition->id] : []];
            $target->policy_state = [...$case['evidence'],
                'recognitionGuru' => in_array($case['mastery'], ['guru', 'master'], true),
                'recognitionMaster' => $case['mastery'] === 'master'];
            $target->production_activated_at = $case['activated'] ? now() : null;
            $snapshot = ClozePilotAvailabilitySnapshot::load([$target->id]);
            $this->assertSame($case['expected'], ClozePolicyEligibility::reason($card, $target, $snapshot), $case['name']);
        }
    }
}
