<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Study\ClozePilot\ClozeContextContent;
use App\Domain\Study\ClozePilot\ClozeContextEvidenceVersion;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ClozePilotEligibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeEvidenceRevisionTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_reading_and_audio_repairs_preserve_evidence_but_changed_prompt_invalidates_it(): void
    {
        ['target' => $target] = $this->pilot();
        $context = ClozePilotContext::query()->where('target_id', $target->id)->firstOrFail();
        $content = ClozeContextContent::published($context);
        ClozeContextEvidenceVersion::update($context, [...$content, 'reading' => 'repaired reading', 'audio_asset_id' => null]);
        $this->assertSame(1, $context->evidence_version);
        ClozeContextEvidenceVersion::update($context, [...$content, 'cue' => 'new hint']);
        $this->assertSame(2, $context->evidence_version);
        ClozeContextEvidenceVersion::update($context, [...$content, 'sentence' => '別'.$content['sentence']]);
        $this->assertSame(3, $context->evidence_version);
    }

    public function test_recognition_mastery_unlocks_use_the_existing_guru_and_master_thresholds(): void
    {
        ['target' => $target, 'production' => $card, 'recognition' => $sibling] = $this->pilot();
        $this->postJson('/api/study/reviews', ['cardId' => $sibling->id, 'grade' => 'easy'])
            ->assertConflict()->assertJsonPath('reason', 'upgrade_required');
        $sibling->study_status = CardStudyStatus::Review;
        $sibling->scheduler_state = ['stability' => 10, 'state' => 2];
        $sibling->saveOrFail();
        $url = '/api/study/cloze-pilot/'.$target->id.'/policy';
        $this->putJson($url, ['expectedVersion' => 0, 'settings' => [
            'path' => 'recognition_first', 'unlockAfter' => 'guru', 'roles' => [$sibling->id => 'audio'],
        ]])->assertOk()->assertJsonPath('target.evidence.recognitionGuru', true);
        $this->assertNotNull(ClozePilotEligibility::availableAt($card->fresh(), $target->fresh()));
        $this->putJson($url, ['expectedVersion' => 1, 'settings' => ['unlockAfter' => 'master']])->assertOk();
        $this->assertNull(ClozePilotEligibility::availableAt($card->fresh(), $target->fresh()));
        $sibling->scheduler_state = ['stability' => 30, 'state' => 2];
        $sibling->saveOrFail();
        $this->putJson($url, ['expectedVersion' => 2, 'settings' => ['unlockAfter' => 'master']])->assertOk();
        $this->assertNotNull(ClozePilotEligibility::availableAt($card->fresh(), $target->fresh()));
    }
}
