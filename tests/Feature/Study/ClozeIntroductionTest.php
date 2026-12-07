<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Study\Models\StudySettings;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeIntroductionTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_reservation_does_not_introduce_or_expose_and_retries_are_immutable(): void
    {
        $f = $this->prepared();
        $first = $this->postJson(str_replace($f['reservationId'], strtoupper($f['reservationId']), $f['reserve']), ['cardId' => strtoupper($f['production']->id)])->assertOk();
        $this->assertDatabaseCount('cloze_introduction_reservations', 1);
        $this->assertDatabaseCount('cloze_exposure_events', 0);
        $this->assertDatabaseCount('cloze_pilot_attempts', 0);
        $this->assertDatabaseCount('card_review_events', 0);
        $this->assertNull($f['production']->fresh()->introduced_at);
        $this->travel(6)->days();
        $this->reserve($f)->assertOk()->assertExactJson($first->json());
        $this->postJson($f['reserve'], ['cardId' => $f['recognition']->id])->assertConflict();
        $this->actingAs(User::factory()->create());
        $this->reserve($f)->assertNotFound();
    }

    public function test_reserved_first_grade_introduces_once_and_preserves_retry(): void
    {
        $f = $this->prepared();
        $reservation = $this->reserve($f)->assertOk()->json();
        $this->travel(1)->seconds();
        $event = $this->grade($f);
        $response = $this->postJson($f['url'].'/events', $event)->assertOk()->assertJsonPath('outcome.status', 'graded');
        $this->assertNotNull($f['production']->fresh()->introduced_at);
        $this->assertDatabaseCount('card_review_events', 1);
        $this->postJson($f['url'].'/events', $event)->assertOk()->assertExactJson($response->json());
        $this->reserve($f)->assertOk()->assertExactJson($reservation);
        $this->assertDatabaseCount('card_review_events', 1);
        $this->assertSame(0, $f['lease']['snapshot']['target']['evidence']['productionRun']['dayCount']);
        $freshUrl = '/api/study/cloze-pilot/'.$f['target']->id.'/offline/'.$this->id();
        $this->postJson($freshUrl)->assertOk()->assertJsonPath('lease.snapshot.target.evidence.productionRun.dayCount', 1);
        $this->postJson($f['url'])->assertOk()->assertJsonPath('lease.snapshot.target.evidence.productionRun.dayCount', 0);
    }

    public function test_unreserved_new_grade_is_practice(): void
    {
        $f = $this->prepared();
        $this->postJson($f['url'].'/events', $this->grade($f))->assertOk()->assertJsonPath('outcome.reason', 'new_card_requires_reservation');
        $this->assertNull($f['production']->fresh()->introduced_at);
        $this->assertDatabaseCount('card_review_events', 0);
    }

    public function test_reservation_after_display_cannot_authorize_an_earlier_prompt(): void
    {
        $f = $this->prepared();
        $event = $this->grade($f);
        $this->travel(1)->seconds();
        $this->reserve($f)->assertOk();
        $this->postJson($f['url'].'/events', $event)->assertOk()->assertJsonPath('outcome.reason', 'new_card_requires_reservation');
        $this->assertDatabaseCount('card_review_events', 0);
    }

    public function test_new_reservations_require_current_bundle_and_queue_eligibility(): void
    {
        $f = $this->prepared();
        $f['production']->forceFill(['new_queue_position' => null])->saveOrFail();
        $this->reserve($f)->assertConflict();
        $f['production']->forceFill(['new_queue_position' => 1])->saveOrFail();
        $settings = new StudySettings;
        $settings->forceFill(['user_id' => $f['user']->id, 'standard_lane_weight' => 0])->saveOrFail();
        $this->reserve($f)->assertConflict();
        StudySettings::query()->where('user_id', $f['user']->id)->update(['standard_lane_weight' => 1]);
        $this->travel(6)->days();
        $this->reserve($f)->assertConflict();
        $this->assertDatabaseCount('cloze_introduction_reservations', 0);
    }

    public function test_invalid_and_foreign_cards_do_not_create_reservations(): void
    {
        $f = $this->prepared();
        $this->postJson($f['reserve'], ['cardId' => ['invalid']])->assertUnprocessable();
        $this->postJson($f['reserve'], ['cardId' => $this->id()])->assertNotFound();
        $this->reserve($f)->assertOk();
        $this->postJson($f['url'].'/introductions/'.$this->id(), ['cardId' => $f['production']->id])->assertConflict();
        $this->assertDatabaseCount('cloze_introduction_reservations', 1);
    }

    private function prepared(): array
    {
        $this->travelTo(Carbon::parse('2026-12-07T12:00:00.000Z'));
        $f = $this->pilot();
        $f['production']->forceFill(['study_status' => CardStudyStatus::New, 'introduced_at' => null, 'new_queue_position' => 1])->saveOrFail();
        $f['target']->forceFill(['remaining_context_ids' => array_column($f['definition']['contexts'], 'id')])->saveOrFail();
        $url = '/api/study/cloze-pilot/'.$f['target']->id.'/offline/'.$this->id();
        $lease = $this->postJson($url)->assertOk()->json('lease');
        $reservationId = $this->id();
        $this->travel(1)->seconds();

        return [...$f, 'url' => $url, 'lease' => $lease, 'reservationId' => $reservationId, 'reserve' => $url.'/introductions/'.$reservationId];
    }

    private function reserve(array $f): TestResponse
    {
        return $this->postJson($f['reserve'], ['cardId' => $f['production']->id]);
    }

    private function grade(array $f): array
    {
        $context = collect($f['lease']['snapshot']['contexts'])->firstWhere('id', $f['lease']['snapshot']['rotation']['remainingContextIds'][0]);

        return ['id' => $this->id(), 'attemptId' => $this->id(), 'cardId' => $f['production']->id,
            'kind' => 'review', 'contextId' => $context['id'], 'contextRevision' => $context['revision'],
            'shownAt' => now()->toJSON(), 'revealedAt' => now()->toJSON(), 'reviewedAt' => now()->toJSON(),
            'rating' => 'good', 'timeZone' => 'America/New_York'];
    }

    private function id(): string
    {
        return strtolower((string) Str::ulid());
    }
}
