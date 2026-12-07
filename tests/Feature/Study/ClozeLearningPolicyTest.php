<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Study\ClozePilot\ClozePilotEligibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeLearningPolicyTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_policy_requires_owned_roles_and_current_version(): void
    {
        ['target' => $target, 'production' => $card, 'recognition' => $sibling] = $this->pilot();
        $url = '/api/study/cloze-pilot/'.$target->id.'/policy';
        $this->putJson($url, ['expectedVersion' => 0, 'settings' => ['roles' => [$card->id => 'audio']]])->assertUnprocessable();
        $this->putJson($url, ['expectedVersion' => 0, 'settings' => ['roles' => [$sibling->id => 'audio']]])
            ->assertOk()->assertJsonPath('target.policyVersion', 1)->assertJsonPath('target.policy.replaceAudio', false);
        $this->putJson($url, ['expectedVersion' => 0, 'settings' => ['roles' => [strtoupper($sibling->id) => 'audio'], 'enabled' => '1']])
            ->assertOk()->assertJsonPath('target.policyVersion', 1);
        $this->putJson($url, ['expectedVersion' => 0, 'settings' => ['enabled' => false]])->assertConflict();
        $this->assertNull(ClozePilotEligibility::availableAt($sibling->fresh(), $target->fresh()));
        $this->putJson($url, ['expectedVersion' => 1, 'settings' => ['path' => 'keep_both']])->assertOk();
        $this->assertNotNull(ClozePilotEligibility::availableAt($sibling->fresh(), $target->fresh()));
    }

    public function test_production_success_unlocks_new_audio_but_preserves_separation_and_undo_relocks(): void
    {
        ['target' => $target, 'recognition' => $sibling] = $this->pilot();
        $this->putJson('/api/study/cloze-pilot/'.$target->id.'/policy', [
            'expectedVersion' => 0, 'settings' => ['roles' => [$sibling->id => 'audio'], 'separationHours' => 48],
        ])->assertOk();
        $attempt = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'hard')->assertOk();
        $this->assertTrue($target->fresh()->policy_state['productionSuccess']);
        $available = ClozePilotEligibility::availableAt($sibling->fresh(), $target->fresh());
        $this->assertGreaterThanOrEqual(now()->addHours(48)->timestamp, $available->timestamp);
        $this->deleteJson('/api/card-review-events/'.$attempt['id'])->assertOk();
        $this->assertFalse($target->fresh()->policy_state['productionSuccess']);
        $this->assertNull(ClozePilotEligibility::availableAt($sibling->fresh(), $target->fresh()));
    }

    public function test_reading_is_protected_and_disabling_production_restores_only_feature_owned_pause(): void
    {
        ['target' => $target, 'recognition' => $sibling] = $this->pilot();
        $url = '/api/study/cloze-pilot/'.$target->id.'/policy';
        $this->putJson($url, ['expectedVersion' => 0, 'settings' => ['roles' => [$sibling->id => 'meaning']]])->assertOk();
        $this->beginPilot($target->id);
        $this->assertNull(ClozePilotEligibility::availableAt($sibling->fresh(), $target->fresh()));
        $this->putJson($url, ['expectedVersion' => 1, 'settings' => ['roles' => [$sibling->id => 'reading']]])->assertOk();
        $this->assertNotNull(ClozePilotEligibility::availableAt($sibling->fresh(), $target->fresh()));
        $this->putJson($url, ['expectedVersion' => 2, 'settings' => ['roles' => [$sibling->id => 'meaning'], 'enabled' => false]])->assertOk();
        $this->assertNotNull(ClozePilotEligibility::availableAt($sibling->fresh(), $target->fresh()));
        $sibling->study_status = CardStudyStatus::Suspended;
        $sibling->saveOrFail();
        $this->assertNull(ClozePilotEligibility::availableAt($sibling->fresh(), $target->fresh()));
    }

    public function test_recognition_first_requires_success_and_does_not_pause_its_prerequisite(): void
    {
        ['target' => $target, 'production' => $card, 'recognition' => $sibling] = $this->pilot();
        $this->putJson('/api/study/cloze-pilot/'.$target->id.'/policy', [
            'expectedVersion' => 0, 'settings' => ['path' => 'recognition_first', 'roles' => [$sibling->id => 'meaning']],
        ])->assertOk();
        $attempt = $this->beginPilot($target->id);
        $this->assertSame($sibling->id, $attempt['card']['syncId']);
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'good')->assertOk();
        $this->assertNotNull(ClozePilotEligibility::availableAt($card->fresh(), $target->fresh()));
        $this->assertGreaterThan(now()->timestamp, ClozePilotEligibility::availableAt($card->fresh(), $target->fresh())->timestamp);
    }
}
