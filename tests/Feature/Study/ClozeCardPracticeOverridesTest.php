<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\ClozePilot\ClozePilotAccess;
use App\Domain\Study\ClozePilot\ClozePilotEligibility;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozePilot\ClozePolicySettings;
use App\Domain\Study\ClozePilot\UpdateClozePolicy;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeCardPracticeOverridesTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_duplicate_schedule_can_be_restored_and_retired_without_changing_history(): void
    {
        ['target' => $target, 'recognition' => $sibling] = $this->pilot();
        $this->assertSame([], ClozePolicySettings::forTarget($target)['keepCardIds']);
        $target->policy_settings = ['roles' => [$sibling->id => 'duplicate_production']];
        $target->saveOrFail();
        $before = $sibling->fresh()->getRawOriginal();
        $this->assertNull(ClozePilotEligibility::availableAt($sibling, $target));
        $url = '/api/study/cloze-pilot/'.$target->id.'/policy';
        $this->withoutMiddleware(TrimStrings::class);
        $this->putJson($url, ['expectedVersion' => 0, 'settings' => ['keepCardIds' => [' '.strtoupper($sibling->id).' ']]])
            ->assertOk()->assertJsonPath('target.policy.keepCardIds', [$sibling->id]);
        $this->assertNotNull(ClozePilotEligibility::availableAt($sibling->fresh(), $target->fresh()));
        $this->putJson($url, ['expectedVersion' => 0, 'settings' => ['keepCardIds' => [$sibling->id]]])
            ->assertOk()->assertJsonPath('target.policyVersion', 1);
        $this->putJson($url, ['expectedVersion' => 1, 'settings' => ['keepCardIds' => []]])->assertOk();
        $this->assertNull(ClozePilotEligibility::availableAt($sibling->fresh(), $target->fresh()));
        $this->assertSame($before, $sibling->fresh()->getRawOriginal());
        $this->assertDatabaseCount('card_review_events', 0);
        $this->assertSame('duplicate_production', $target->fresh()->policy_settings['roles'][$sibling->id]);
    }

    public function test_override_keeps_sibling_separation_and_manual_suspension(): void
    {
        ['target' => $target, 'recognition' => $sibling] = $this->pilot();
        $this->putJson('/api/study/cloze-pilot/'.$target->id.'/policy', ['expectedVersion' => 0,
            'settings' => ['roles' => [$sibling->id => 'audio'], 'keepCardIds' => [$sibling->id]]])->assertOk();
        $attempt = $this->beginPilot($target->id);
        $this->assertNotNull($attempt);
        $available = ClozePilotEligibility::availableAt($sibling->fresh(), $target->fresh());
        $this->assertGreaterThanOrEqual(now()->addHours(24)->timestamp, $available->timestamp);
        $sibling->study_status = CardStudyStatus::Suspended;
        $sibling->saveOrFail();
        $this->assertNull(ClozePilotEligibility::availableAt($sibling->fresh(), $target->fresh()));
    }

    public function test_overrides_are_limited_to_owned_siblings_and_do_not_replace_roles(): void
    {
        ['target' => $target, 'production' => $anchor, 'recognition' => $sibling] = $this->pilot();
        $foreign = Card::factory()->create();
        $url = '/api/study/cloze-pilot/'.$target->id.'/policy';
        foreach ([$anchor->id, $foreign->id, (string) Str::ulid()] as $id) {
            $this->putJson($url, ['expectedVersion' => 0, 'settings' => ['keepCardIds' => [$id]]])
                ->assertUnprocessable()->assertJsonValidationErrors('settings.keepCardIds');
        }
        $this->putJson($url, ['expectedVersion' => 0, 'settings' => ['roles' => [$anchor->id => 'audio']]])
            ->assertUnprocessable()->assertJsonValidationErrors('settings.roles');
        $this->assertSame(0, $target->fresh()->policy_version);
        $this->putJson($url, ['expectedVersion' => 0, 'settings' => [
            'roles' => [$sibling->id => 'reading'], 'keepCardIds' => [$sibling->id],
        ]])->assertOk()->assertJsonPath('target.policy.roles.'.$sibling->id, 'reading');
        $this->putJson($url, ['expectedVersion' => 0, 'settings' => ['keepCardIds' => []]])->assertConflict();
    }

    public function test_malformed_override_shapes_are_rejected_without_mutation(): void
    {
        ['target' => $target, 'recognition' => $sibling] = $this->pilot();
        $url = '/api/study/cloze-pilot/'.$target->id.'/policy';
        foreach ([null, false, 'word', [null], [123], ['invalid'], [$sibling->id, strtoupper($sibling->id)]] as $ids) {
            $this->putJson($url, ['expectedVersion' => 0, 'settings' => ['keepCardIds' => $ids]])->assertUnprocessable();
        }
        $this->assertSame(0, $target->fresh()->policy_version);
    }

    public function test_direct_action_normalizes_and_validates_overrides(): void
    {
        ['target' => $target, 'recognition' => $sibling, 'user' => $user] = $this->pilot();
        app(ClozePilotAccess::class)->locked($user->id, $target->id, function (ClozePilotTarget $locked) use ($sibling): void {
            app(UpdateClozePolicy::class)->handle($locked, ['expectedVersion' => 0,
                'settings' => ['keepCardIds' => [' '.strtoupper($sibling->id).' ']]]);
        });
        $this->assertSame([$sibling->id], $target->fresh()->policy_settings['keepCardIds']);
        $this->expectException(ValidationException::class);
        app(ClozePilotAccess::class)->locked($user->id, $target->id, function (ClozePilotTarget $locked): void {
            app(UpdateClozePolicy::class)->handle($locked, ['expectedVersion' => 1, 'settings' => ['keepCardIds' => null]]);
        });
    }
}
