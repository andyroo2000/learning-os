<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotAvailabilitySnapshot;
use App\Domain\Study\ClozePilot\ClozePolicyEligibility;
use App\Domain\Study\ClozePilot\ClozeSuccessRun;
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

    public function test_recognition_runs_match_shared_vectors(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/cloze-policy-v1.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($fixture['runCases'] as $case) {
            $run = new ClozeSuccessRun;
            foreach ($case['events'] as $event) {
                $run->accept((new ClozePilotAttempt)->forceFill(['reviewed_at' => $event['at'], 'grade' => $event['rating'],
                    'study_day' => substr($event['at'], 0, 10), 'previous_family_exposed_at' => $event['previous'],
                    'same_day_relearning' => $event['sameDayRelearning'], 'practice' => $event['kind'] === 'practice',
                    'initial_learning' => $event['kind'] === 'lesson', 'primed' => false]));
            }
            $actual = $run->continuation();
            foreach ($case['expected'] as $key => $value) {
                $this->assertSame($value, $actual[$key], $case['name'].': '.$key);
            }
        }
    }
}
