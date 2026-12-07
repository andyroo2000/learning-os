<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Study\ClozeIntroduction\ClozeIntroductionReservation;
use App\Domain\Study\ClozeOffline\ClozeOfflineLease;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeInitialLearningTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_online_teaching_and_quiz_share_one_attempt_without_recall_evidence(): void
    {
        $f = $this->lesson();
        $url = '/api/study/cloze-pilot/'.$f['target']->id.'/begin';
        $input = ['cardId' => strtoupper($f['production']->id), 'lesson' => true];
        $attempt = $this->postJson($url, $input)->assertOk()->assertJsonPath('attempt.initialLearning', true)->json('attempt');
        $this->actOnPilot($f['target']->id, $attempt['id'], 'reveal')->assertOk();
        $this->postJson($url, $input)->assertOk()->assertJsonPath('attempt.id', $attempt['id'])
            ->assertJsonPath('attempt.contextId', $attempt['contextId'])->assertJsonPath('attempt.status', 'revealed');
        $this->postJson($url)->assertOk()->assertJsonPath('attempt.id', $attempt['id'])->assertJsonPath('attempt.initialLearning', true);
        $this->postJson($url, ['cardId' => $f['recognition']->id])->assertOk()->assertJsonPath('attempt', null);
        $this->actOnPilot($f['target']->id, $attempt['id'], 'good')->assertOk()->assertJsonPath('attempt.status', 'graded');
        $this->actOnPilot($f['target']->id, $attempt['id'], 'good')->assertOk();
        $this->assertDatabaseCount('card_review_events', 1);
        $this->assertNotNull($f['production']->fresh()->introduced_at);
        $this->assertNoIndependentEvidence($f);
        $this->travel(2)->days();
        $review = $this->postJson($url, ['cardId' => $f['production']->id])->assertOk()->assertJsonPath('attempt.initialLearning', false)->json('attempt');
        $this->actOnPilot($f['target']->id, $review['id'], 'reveal')->assertOk();
        $this->actOnPilot($f['target']->id, $review['id'], 'good')->assertOk();
        $this->assertSame(1, $f['target']->fresh()->policy_state['productionRun']['dayCount']);
    }

    public function test_online_lesson_mode_cannot_be_changed_or_used_for_existing_reviews(): void
    {
        $f = $this->lesson();
        $url = '/api/study/cloze-pilot/'.$f['target']->id.'/begin';
        foreach ([true, 1, '1'] as $lesson) {
            $this->postJson($url, ['lesson' => $lesson])->assertUnprocessable()->assertJsonValidationErrors('cardId');
        }
        $this->postJson($url, ['lesson' => [], 'cardId' => $f['production']->id])->assertUnprocessable();
        $attempt = $this->postJson($url, ['cardId' => $f['production']->id, 'lesson' => true])->assertOk()->json('attempt');
        $this->postJson($url, ['cardId' => $f['production']->id])->assertConflict();
        $this->assertDatabaseCount('cloze_exposure_events', 1);
        $this->actOnPilot($f['target']->id, $attempt['id'], 'bury')->assertOk();
        $f['production']->forceFill(['study_status' => CardStudyStatus::Review, 'due_at' => now(), 'introduced_at' => now()])->saveOrFail();
        $this->travel(2)->days();
        $this->postJson($url, ['cardId' => $f['production']->id, 'lesson' => true])->assertConflict();
        $this->assertDatabaseCount('card_review_events', 0);
    }

    public function test_offline_lesson_requires_reservation_and_grades_once_without_evidence(): void
    {
        $f = $this->prepared();
        $this->postJson($f['url'].'/introductions/'.$this->id(), ['cardId' => $f['production']->id])->assertOk();
        $event = $this->event($f);
        $this->postJson($f['url'].'/events', $event)->assertOk()->assertJsonPath('outcome.status', 'started');
        $this->travel(1)->seconds();
        $revealed = [...$event, 'id' => $this->id(), 'revealedAt' => now()->toJSON()];
        $this->postJson($f['url'].'/events', $revealed)->assertOk()->assertJsonPath('outcome.status', 'revealed');
        $this->travel(1)->seconds();
        $graded = [...$revealed, 'id' => $this->id(), 'reviewedAt' => now()->toJSON(), 'rating' => 'good'];
        $response = $this->postJson($f['url'].'/events', $graded)->assertOk()->assertJsonPath('outcome.reason', null)->assertJsonPath('outcome.status', 'graded');
        $this->postJson($f['url'].'/events', $graded)->assertOk()->assertExactJson($response->json());
        $this->postJson($f['url'].'/events', [...$graded, 'kind' => 'review'])->assertConflict();
        $this->assertTrue(ClozePilotAttempt::findOrFail($event['attemptId'])->initial_learning);
        $this->assertDatabaseCount('card_review_events', 1);
        $this->assertDatabaseCount('cloze_exposure_events', 3);
        $this->assertNotNull($f['production']->fresh()->introduced_at);
        $this->assertNoIndependentEvidence($f);
    }

    public function test_offline_lesson_cannot_bypass_reservation_or_missing_context(): void
    {
        $f = $this->prepared();
        $event = $this->event($f);
        $this->postJson($f['url'].'/events', [...$event, 'contextId' => null, 'contextRevision' => null])->assertConflict();
        $grade = [...$event, 'revealedAt' => now()->toJSON(), 'reviewedAt' => now()->toJSON(), 'rating' => 'good'];
        $this->postJson($f['url'].'/events', $grade)->assertOk()->assertJsonPath('outcome.reason', 'new_card_requires_reservation');
        $this->assertDatabaseCount('card_review_events', 0);
        $this->assertNull($f['production']->fresh()->introduced_at);
    }

    public function test_reservation_compares_exact_milliseconds(): void
    {
        $f = $this->prepared();
        $this->travelTo(now()->addMilliseconds(123));
        $this->postJson($f['url'].'/introductions/'.$this->id(), ['cardId' => $f['production']->id])->assertOk();
        $lease = ClozeOfflineLease::findOrFail($f['lease']['id']);
        $attempt = (new ClozePilotAttempt)->forceFill(['card_id' => $f['production']->id, 'shown_at' => now()->subMillisecond()]);
        $this->assertFalse(ClozeIntroductionReservation::allows($lease, $attempt));
        $attempt->shown_at = now();
        $this->assertTrue(ClozeIntroductionReservation::allows($lease, $attempt));
        $attempt->shown_at = now()->addMillisecond();
        $this->assertTrue(ClozeIntroductionReservation::allows($lease, $attempt));
        $this->assertFalse($attempt->isFillable('initial_learning'));
    }

    public function test_offset_timestamps_authorize_the_same_reserved_instant(): void
    {
        $f = $this->prepared();
        $this->postJson($f['url'].'/introductions/'.$this->id(), ['cardId' => $f['production']->id])->assertOk();
        $offset = now()->setTimezone('America/New_York')->format('Y-m-d\TH:i:s.vP');
        $event = [...$this->event($f), 'shownAt' => $offset, 'revealedAt' => $offset, 'reviewedAt' => $offset, 'rating' => 'good'];
        $this->postJson($f['url'].'/events', $event)->assertOk()->assertJsonPath('outcome.status', 'graded');
        $attempt = ClozePilotAttempt::findOrFail($event['attemptId']);
        $this->assertSame(now()->toJSON(), $attempt->shown_at->toJSON());
        $this->assertSame(now()->toJSON(), $f['production']->fresh()->introduced_at->toJSON());
    }

    public function test_offline_lesson_against_a_mature_card_is_acknowledged_as_practice(): void
    {
        $f = $this->prepared(new: false);
        $event = [...$this->event($f), 'revealedAt' => now()->toJSON(), 'reviewedAt' => now()->toJSON(), 'rating' => 'good'];
        $response = $this->postJson($f['url'].'/events', $event)->assertOk()
            ->assertJsonPath('outcome.status', 'practice')->assertJsonPath('outcome.reason', 'lesson_requires_new_card');
        $this->postJson($f['url'].'/events', $event)->assertOk()->assertExactJson($response->json());
        $this->assertDatabaseCount('card_review_events', 0);
    }

    private function assertNoIndependentEvidence(array $f): void
    {
        $state = $f['target']->fresh()->policy_state;
        $this->assertFalse($state['productionSuccess']);
        $this->assertFalse($state['meaningRetirementEarned']);
        $this->assertSame(0, $state['productionRun']['dayCount']);
    }

    private function lesson(): array
    {
        $this->travelTo(Carbon::parse('2026-12-07T12:00:00.000Z'));
        $f = $this->pilot();
        $f['production']->forceFill(['new_queue_position' => 0])->saveOrFail();
        $f['target']->forceFill(['remaining_context_ids' => array_column($f['definition']['contexts'], 'id')])->saveOrFail();

        return $f;
    }

    private function prepared(bool $new = true): array
    {
        $f = $this->lesson();
        if (! $new) {
            $f['production']->forceFill(['study_status' => CardStudyStatus::Review, 'introduced_at' => now()->subDay(), 'due_at' => now()->subMinute()])->saveOrFail();
        }
        $url = '/api/study/cloze-pilot/'.$f['target']->id.'/offline/'.$this->id();
        $lease = $this->postJson($url)->assertOk()->json('lease');

        return [...$f, 'url' => $url, 'lease' => $lease];
    }

    private function event(array $f): array
    {
        $context = collect($f['lease']['snapshot']['contexts'])->firstWhere('id', $f['lease']['snapshot']['rotation']['remainingContextIds'][0]);

        return ['id' => $this->id(), 'attemptId' => $this->id(), 'kind' => 'lesson', 'cardId' => $f['production']->id,
            'contextId' => $context['id'], 'contextRevision' => $context['revision'],
            'shownAt' => now()->toJSON(), 'timeZone' => 'America/New_York'];
    }

    private function id(): string
    {
        return strtolower((string) Str::ulid());
    }
}
