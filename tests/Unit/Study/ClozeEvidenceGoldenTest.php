<?php

namespace Tests\Unit\Study;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozeSameDayRelearning;
use App\Domain\Study\ClozePilot\ClozeSuccessRun;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ClozeEvidenceGoldenTest extends TestCase
{
    public function test_same_day_classification_matches_shared_vectors(): void
    {
        foreach ($this->fixture()['sameDayCases'] as $case) {
            $card = (new Card)->forceFill(['study_status' => $case['queueState'], 'last_reviewed_at' => $case['lastReviewedAt']]);
            $actual = ClozeSameDayRelearning::forCard($card, Carbon::parse($case['shownAt']), $case['timeZone']);
            $this->assertSame($case['expected'], $actual, $case['name']);
        }
    }

    public function test_success_runs_match_shared_vectors(): void
    {
        foreach ($this->fixture()['runCases'] as $case) {
            $run = new ClozeSuccessRun;
            foreach ($case['events'] as $event) {
                $reviewed = Carbon::parse($event['reviewedAt']);
                $attempt = (new ClozePilotAttempt)->forceFill(['context_id' => $event['contextId'], 'grade' => $event['rating'],
                    'reviewed_at' => $reviewed, 'study_day' => $reviewed->copy()->setTimezone($event['timeZone'])->toDateString(),
                    'same_day_relearning' => $event['sameDayRelearning'], 'practice' => $event['kind'] === 'practice',
                    'initial_learning' => $event['kind'] === 'lesson', 'primed' => false]);
                $run->accept($attempt);
            }
            $expected = $case['expected'];
            $this->assertSame($expected['diverse'], $run->diverse(), $case['name']);
            $this->assertSame($expected['ready'], $run->productionReady(), $case['name']);
            unset($expected['diverse'], $expected['ready']);
            foreach (['firstReviewedAt', 'lastReviewedAt'] as $key) {
                $expected[$key] = $expected[$key] === null ? null : Carbon::parse($expected[$key])->toJSON();
            }
            $this->assertSame($expected, $run->snapshot(), $case['name']);
        }
    }

    private function fixture(): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/cloze-evidence-v1.json')), true, flags: JSON_THROW_ON_ERROR);
    }
}
