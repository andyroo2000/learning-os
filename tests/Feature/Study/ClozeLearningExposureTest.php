<?php

namespace Tests\Feature\Study;

use App\Domain\Reviews\Models\CardReviewEvent;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ClozePilotEligibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeLearningExposureTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_intervening_editor_preview_makes_open_review_practice_without_advancing_schedule(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $attempt = $this->beginPilot($target->id);
        $context = ClozePilotContext::query()->findOrFail($attempt['contextId']);
        $this->travel(1)->seconds();
        $this->putJson('/api/study/cloze-pilot/'.$target->id.'/contexts/'.$context->id, [
            'action' => 'preview', 'expectedVersion' => $context->editor_version, 'previewId' => (string) Str::ulid(),
        ])->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'easy')->assertOk()->assertJsonPath('attempt.status', 'practice');
        $this->actOnPilot($target->id, $attempt['id'], 'easy')->assertOk();
        $this->assertNull($card->fresh()->introduced_at);
        $this->assertSame(0, CardReviewEvent::query()->count());
        $this->assertTrue(ClozePilotAttempt::findOrFail($attempt['id'])->primed);
        $this->assertGreaterThan(now()->timestamp, ClozePilotEligibility::availableAt($card->fresh(), $target)->timestamp);
    }

    public function test_timezone_change_cannot_shorten_recorded_separation(): void
    {
        $this->travelTo(Carbon::parse('2026-11-01T04:30:00Z'));
        ['target' => $target, 'recognition' => $sibling] = $this->pilot();
        $this->beginPilot($target->id);
        $target->time_zone = 'Asia/Tokyo';
        $target->saveOrFail();
        $this->assertSame('2026-11-02T05:00:00+00:00', ClozePilotEligibility::availableAt($sibling->fresh(), $target)->toIso8601String());
    }
}
