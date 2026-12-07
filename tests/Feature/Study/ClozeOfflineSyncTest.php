<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Reviews\Support\CardReviewStateSnapshot;
use App\Domain\Study\ClozeOffline\ClozeOfflineLease;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Sync\Actions\RecordSyncFeedEntryAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeOfflineSyncTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_late_preview_removes_primed_review_and_preserves_manual_due_change(): void
    {
        $fixture = $this->prepared();
        ['target' => $target, 'production' => $card] = $fixture;
        $preview = $this->event($fixture, 'preview');
        $this->travel(2)->seconds();
        $attempt = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'good')->assertOk();
        $this->assertDatabaseCount('card_review_events', 1);
        $manualDue = now()->addMonth()->toJSON();
        $card->refresh()->forceFill(['due_at' => $manualDue])->saveOrFail();
        $response = $this->postJson($fixture['url'], $preview)->assertOk();
        $response->assertJsonPath('outcome.invalidatedReviewIds', [$attempt['id']]);
        $this->assertDatabaseCount('card_review_events', 0);
        $this->assertSame($manualDue, $card->fresh()->due_at->toJSON());
        $this->assertNotNull(ClozePilotAttempt::findOrFail($attempt['id'])->reconciled_review);
        $count = DB::table('sync_feed_entries')->count();
        $exposures = DB::table('cloze_exposure_events')->count();
        $this->postJson($fixture['url'], $preview)->assertOk()->assertExactJson($response->json());
        $this->assertDatabaseCount('sync_feed_entries', $count);
        $this->assertDatabaseCount('cloze_exposure_events', $exposures);
    }

    public function test_unprimed_offline_review_advances_once_and_rejects_changed_retry(): void
    {
        $fixture = $this->prepared();
        $input = $this->event($fixture, 'review');
        $input['revealedAt'] = now()->addSecond()->toJSON();
        $input['reviewedAt'] = now()->addSeconds(2)->toJSON();
        $input['rating'] = 'good';
        $this->travel(3)->seconds();
        $response = $this->postJson($fixture['url'], $input)->assertOk()->assertJsonPath('outcome.status', 'graded');
        $state = CardReviewStateSnapshot::beforeReview($fixture['production']->fresh());
        $this->assertDatabaseCount('card_review_events', 1);
        $this->postJson($fixture['url'], $input)->assertOk()->assertExactJson($response->json());
        $this->assertSame($state, CardReviewStateSnapshot::beforeReview($fixture['production']->fresh()));
        $this->postJson($fixture['url'], [...$input, 'rating' => 'easy'])->assertConflict();
        $this->assertDatabaseCount('card_review_events', 1);
        $preview = [...$this->event($fixture, 'preview'), 'shownAt' => $input['shownAt']];
        $this->postJson($fixture['url'], $preview)->assertOk()->assertJsonPath('outcome.invalidatedReviewIds', [$input['attemptId']]);
        $this->postJson($fixture['url'], $input)->assertOk()->assertExactJson($response->json());
        $this->assertDatabaseCount('card_review_events', 0);
        $this->assertDatabaseHas('sync_feed_entries', ['resource_id' => $input['attemptId'], 'operation' => 'delete']);
    }

    public function test_preview_uploaded_first_makes_later_offline_recall_practice(): void
    {
        $fixture = $this->prepared();
        $this->postJson($fixture['url'], $this->event($fixture, 'audio'))->assertOk();
        $this->travel(2)->seconds();
        $input = [...$this->event($fixture, 'review'), 'revealedAt' => now()->toJSON(), 'reviewedAt' => now()->toJSON(), 'rating' => 'good'];
        $this->postJson($fixture['url'], $input)->assertOk()->assertJsonPath('outcome.reason', 'primed');
        $this->assertDatabaseCount('card_review_events', 0);
    }

    public function test_incremental_prompt_reveal_grade_keeps_a_frozen_identity(): void
    {
        $fixture = $this->prepared();
        $input = $this->event($fixture, 'review');
        $this->postJson($fixture['url'], $input)->assertOk()->assertJsonPath('outcome.status', 'started');
        $this->actOnPilot($fixture['target']->id, $input['attemptId'], 'reveal')->assertConflict();
        $this->travel(1)->seconds();
        $input = [...$input, 'id' => $this->id(), 'revealedAt' => now()->toJSON()];
        $this->postJson($fixture['url'], $input)->assertOk()->assertJsonPath('outcome.status', 'revealed');
        $this->travel(1)->seconds();
        $input = [...$input, 'id' => $this->id(), 'reviewedAt' => now()->toJSON(), 'rating' => 'good'];
        $this->postJson($fixture['url'], $input)->assertOk()->assertJsonPath('outcome.status', 'graded');
        $this->assertDatabaseCount('cloze_exposure_events', 3);
        $this->assertDatabaseCount('card_review_events', 1);
        $this->postJson($fixture['url'], [...$input, 'id' => $this->id(), 'shownAt' => Carbon::parse($input['shownAt'])->addMillisecond()->toJSON()])->assertConflict();
    }

    public function test_manual_suspension_turns_offline_grade_into_practice(): void
    {
        $fixture = $this->prepared();
        $fixture['production']->forceFill(['study_status' => CardStudyStatus::Suspended])->saveOrFail();
        $input = [...$this->event($fixture, 'review'), 'revealedAt' => now()->toJSON(), 'reviewedAt' => now()->toJSON(), 'rating' => 'good'];
        $this->postJson($fixture['url'], $input)->assertOk()->assertJsonPath('outcome.reason', 'manual_state_changed');
        $this->assertDatabaseCount('card_review_events', 0);
        $this->assertSame(CardStudyStatus::Suspended, $fixture['production']->fresh()->study_status);
    }

    public function test_invalid_phase_and_outside_window_are_side_effect_free(): void
    {
        $fixture = $this->prepared();
        $input = $this->event($fixture, 'preview');
        $this->postJson($fixture['url'], [...$input, 'reviewedAt' => now()->toJSON()])->assertUnprocessable();
        $this->postJson($fixture['url'], [...$input, 'shownAt' => now()->subDay()->toJSON()])->assertUnprocessable();
        $this->postJson($fixture['url'], [...$input, 'shownAt' => 'tomorrow'])->assertUnprocessable();
        $this->postJson($fixture['url'], [...$input, 'timeZone' => 'Asia/Tokyo'])->assertUnprocessable();
        $this->assertDatabaseCount('cloze_exposure_events', 0);
        $this->assertDatabaseCount('cloze_offline_receipts', 0);
    }

    public function test_earlier_phase_arriving_late_is_an_idempotent_prefix(): void
    {
        $fixture = $this->prepared();
        $prompt = $this->event($fixture, 'review');
        $this->travel(2)->seconds();
        $grade = [...$prompt, 'id' => $this->id(), 'revealedAt' => now()->toJSON(), 'reviewedAt' => now()->toJSON(), 'rating' => 'good'];
        $this->postJson($fixture['url'], $grade)->assertOk()->assertJsonPath('outcome.status', 'graded');
        $before = CardReviewStateSnapshot::beforeReview($fixture['production']->fresh());
        $this->postJson($fixture['url'], $prompt)->assertOk()->assertJsonPath('outcome.status', 'graded');
        $this->assertSame($before, CardReviewStateSnapshot::beforeReview($fixture['production']->fresh()));
        $this->assertDatabaseCount('card_review_events', 1);
        $this->assertDatabaseCount('cloze_exposure_events', 3);
    }

    public function test_unknown_bundle_version_and_missing_card_fail_without_writes(): void
    {
        $fixture = $this->prepared();
        $lease = ClozeOfflineLease::findOrFail($fixture['lease']['id']);
        $original = $lease->snapshot;
        $lease->snapshot = [...$original, 'version' => 2];
        $lease->saveOrFail();
        $input = $this->event($fixture, 'preview');
        $this->postJson($fixture['url'], $input)->assertConflict();
        $lease->snapshot = [...$original, 'cards' => []];
        $lease->saveOrFail();
        $this->postJson($fixture['url'], $input)->assertNotFound();
        $this->assertDatabaseCount('cloze_exposure_events', 0);
        $this->assertDatabaseCount('cloze_offline_receipts', 0);
    }

    public function test_sync_reads_a_bounded_window_and_checks_for_a_prior_seed(): void
    {
        $fixture = $this->prepared();
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $this->postJson($fixture['url'], $this->event($fixture, 'preview'))->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $historyReads = array_filter($queries, fn (array $query): bool => str_starts_with($query['query'], 'select * from "cloze_exposure_events"'));
        $this->assertCount(2, $historyReads);
    }

    public function test_reconciliation_failure_rolls_back_audit_tombstone_and_receipt(): void
    {
        $fixture = $this->prepared();
        $input = $this->event($fixture, 'audio');
        $this->travel(2)->seconds();
        $online = $this->beginPilot($fixture['target']->id);
        $this->actOnPilot($fixture['target']->id, $online['id'], 'reveal')->assertOk();
        $this->actOnPilot($fixture['target']->id, $online['id'], 'good')->assertOk();
        $before = CardReviewStateSnapshot::beforeReview($fixture['production']->fresh());
        $mock = \Mockery::mock(RecordSyncFeedEntryAction::class);
        $mock->shouldReceive('handle')->once()->andThrow(new \RuntimeException('injected feed failure'));
        $this->instance(RecordSyncFeedEntryAction::class, $mock);
        $this->withoutExceptionHandling();
        try {
            $this->postJson($fixture['url'], $input);
            $this->fail('Expected the injected sync failure.');
        } catch (\RuntimeException $failure) {
            $this->assertSame('injected feed failure', $failure->getMessage());
        }
        $this->assertDatabaseCount('card_review_events', 1);
        $this->assertDatabaseCount('cloze_offline_receipts', 0);
        $this->assertDatabaseCount('cloze_exposure_events', 3);
        $this->assertNull(ClozePilotAttempt::findOrFail($online['id'])->reconciled_review);
        $this->assertSame($before, CardReviewStateSnapshot::beforeReview($fixture['production']->fresh()));
        app()->forgetInstance(RecordSyncFeedEntryAction::class);
        $this->postJson($fixture['url'], $input)->assertOk();
        $this->assertDatabaseCount('card_review_events', 0);
    }

    public function test_expired_bundle_accepts_late_upload_only_for_times_inside_its_window(): void
    {
        $fixture = $this->prepared();
        $input = $this->event($fixture, 'preview');
        $this->travel(6)->days();
        $this->postJson($fixture['url'], $input)->assertOk();
        $this->postJson($fixture['url'], [...$this->event($fixture, 'preview'), 'shownAt' => now()->toJSON()])->assertUnprocessable();
        $this->assertDatabaseCount('cloze_offline_receipts', 1);
    }

    public function test_invalidating_first_context_reapplies_cap_to_a_later_diverse_review(): void
    {
        $fixture = $this->prepared();
        $fixture['recognition']->forceFill(['study_status' => CardStudyStatus::Suspended])->saveOrFail();
        $preview = $this->event($fixture, 'audio');
        $this->travel(2)->seconds();
        $first = $this->beginPilot($fixture['target']->id);
        $this->actOnPilot($fixture['target']->id, $first['id'], 'reveal')->assertOk();
        $this->actOnPilot($fixture['target']->id, $first['id'], 'easy')->assertOk();
        $this->travel(8)->days();
        $second = $this->beginPilot($fixture['target']->id);
        $this->assertNotSame($first['contextId'], $second['contextId']);
        $this->actOnPilot($fixture['target']->id, $second['id'], 'reveal')->assertOk();
        $this->actOnPilot($fixture['target']->id, $second['id'], 'easy')->assertOk();
        $card = $fixture['production']->fresh();
        $this->assertTrue($card->due_at->gt(now()->addDays(7)));
        $this->postJson($fixture['url'], $preview)->assertOk()->assertJsonPath('outcome.invalidatedReviewIds', [$first['id']]);
        $this->assertDatabaseCount('card_review_events', 1);
        $this->assertSame(7, ClozePilotAttempt::findOrFail($second['id'])->interval_cap['days']);
        $this->assertTrue($card->fresh()->due_at->lte(now()->addDays(7)));
        $this->assertFalse($fixture['target']->fresh()->policy_state['diverse']);
    }

    public function test_short_learning_retry_after_success_does_not_count_as_independent_evidence(): void
    {
        $fixture = $this->prepared(['study_status' => CardStudyStatus::Learning,
            'last_reviewed_at' => '2026-12-07T11:50:00.000Z', 'failed_at' => null]);
        $input = [...$this->event($fixture, 'review'), 'revealedAt' => now()->toJSON(),
            'reviewedAt' => now()->toJSON(), 'rating' => 'good'];
        $this->postJson($fixture['url'], $input)->assertOk()->assertJsonPath('outcome.status', 'graded');
        $this->assertTrue(ClozePilotAttempt::findOrFail($input['attemptId'])->same_day_relearning);
        $this->assertSame(0, $fixture['target']->fresh()->policy_state['productionRun']['dayCount']);
        $this->assertDatabaseCount('card_review_events', 1);
    }

    private function prepared(array $state = []): array
    {
        $this->travelTo(Carbon::parse('2026-12-07T12:00:00.000Z'));
        $fixture = $this->pilot();
        $fixture['production']->forceFill(['study_status' => CardStudyStatus::Review,
            'introduced_at' => now()->subDay(), 'due_at' => now()->subMinute(), ...$state])->saveOrFail();
        $fixture['target']->forceFill(['remaining_context_ids' => array_column($fixture['definition']['contexts'], 'id')])->saveOrFail();
        $url = '/api/study/cloze-pilot/'.$fixture['target']->id.'/offline/'.$this->id();
        $lease = $this->postJson($url)->assertOk()->json('lease');
        $this->travel(1)->seconds();

        return [...$fixture, 'url' => $url.'/events', 'lease' => $lease];
    }

    private function event(array $fixture, string $kind): array
    {
        $id = $fixture['lease']['snapshot']['rotation']['remainingContextIds'][0];
        $context = collect($fixture['lease']['snapshot']['contexts'])->firstWhere('id', $id);

        return ['id' => $this->id(), 'attemptId' => $this->id(), 'cardId' => $fixture['production']->id,
            'kind' => $kind, 'contextId' => $context['id'], 'contextRevision' => $context['revision'],
            'shownAt' => now()->toJSON(), 'timeZone' => 'America/New_York'];
    }

    private function id(): string
    {
        return strtolower((string) Str::ulid());
    }
}
