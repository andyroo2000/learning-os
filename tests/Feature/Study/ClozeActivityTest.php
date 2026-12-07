<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeActivityTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_practice_bypasses_separation_but_does_not_change_schedules_or_rotation(): void
    {
        ['target' => $target, 'production' => $production, 'recognition' => $recognition] = $this->pilot();
        $scheduled = $this->beginPilot($target->id);
        $before = $recognition->fresh()->getRawOriginal();
        $rotation = $target->fresh()->remaining_context_ids;
        $id = strtolower((string) Str::ulid());
        $url = $this->url($target->id, $id);
        $input = ['kind' => 'practice', 'cardId' => $recognition->id];
        $this->postJson($url, $input)->assertOk()->assertJsonPath('attempt.practice', true);
        $this->actOnPilot($target->id, $id, 'reveal')->assertOk();
        $this->actOnPilot($target->id, $id, 'good')->assertOk()->assertJsonPath('attempt.status', 'practice');
        $events = DB::table('cloze_exposure_events')->count();
        $this->postJson($url, $input)->assertOk()->assertJsonPath('attempt.status', 'practice');
        $this->assertDatabaseCount('cloze_exposure_events', $events);
        $this->assertSame($before, $recognition->fresh()->getRawOriginal());
        $this->assertSame($rotation, $target->fresh()->remaining_context_ids);
        $this->assertDatabaseCount('card_review_events', 0);
        $this->assertSame($scheduled['id'], $this->beginPilot($target->id)['id']);
        $this->actOnPilot($target->id, $scheduled['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $scheduled['id'], 'good')->assertOk()->assertJsonPath('attempt.status', 'practice');
        $this->assertNull($production->fresh()->introduced_at);
    }

    public function test_activity_retry_preserves_exposure_and_rejects_different_identity(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $id = strtolower((string) Str::ulid());
        $url = $this->url($target->id, $id);
        $input = ['kind' => 'audio', 'cardId' => strtoupper($card->id)];
        $this->postJson($url, $input)->assertOk();
        $before = DB::table('cloze_exposure_events')->first();
        $this->travel(5)->minutes();
        $this->postJson($url, $input)->assertOk();
        $this->assertDatabaseCount('cloze_exposure_events', 1);
        $this->assertEquals($before, DB::table('cloze_exposure_events')->first());
        $this->assertSame('audio', $before->kind);
        $this->assertFalse(ClozePilotAttempt::findOrFail($id)->practice);
        $this->assertSame([], ClozePilotAttempt::findOrFail($id)->card_snapshot);
        $this->postJson($url, [...$input, 'kind' => 'preview'])->assertConflict();
        $this->actingAs(User::factory()->create());
        $this->postJson($url, $input)->assertNotFound();
    }

    public function test_preview_primes_a_pending_review_without_grading_or_extending_retried_exposure(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07T05:00:00.900Z'));
        ['target' => $target, 'production' => $card] = $this->pilot();
        $scheduled = $this->beginPilot($target->id);
        $url = $this->url($target->id, strtolower((string) Str::ulid()));
        $this->postJson($url, ['kind' => 'preview', 'cardId' => $card->id])->assertOk();
        $this->actOnPilot($target->id, $scheduled['id'], 'reveal')->assertOk();
        $count = DB::table('cloze_exposure_events')->count();
        $this->actOnPilot($target->id, $scheduled['id'], 'reveal')->assertOk();
        $this->assertDatabaseCount('cloze_exposure_events', $count);
        $this->actOnPilot($target->id, $scheduled['id'], 'good')->assertOk()->assertJsonPath('attempt.primed', true);
        $this->assertDatabaseCount('card_review_events', 0);
    }

    public function test_resuming_records_a_new_event_without_erasing_prompt_or_reveal_history(): void
    {
        ['target' => $target] = $this->pilot();
        $scheduled = $this->beginPilot($target->id);
        $first = DB::table('cloze_exposure_events')->first();
        $this->travel(1)->minutes();
        $this->actOnPilot($target->id, $scheduled['id'], 'reveal')->assertOk();
        $this->travel(1)->minutes();
        $this->assertSame($scheduled['id'], $this->beginPilot($target->id)['id']);
        $this->assertDatabaseCount('cloze_exposure_events', 3);
        $this->assertEquals($first, DB::table('cloze_exposure_events')->where('id', $first->id)->first());
        $this->assertSame(['display', 'reveal', 'display'], DB::table('cloze_exposure_events')->orderBy('occurred_at')->pluck('kind')->all());
        $this->assertSame($first->attempt_id, ClozePilotAttempt::findOrFail($scheduled['id'])->id);
    }

    public function test_manual_suspension_and_foreign_cards_cannot_be_bypassed(): void
    {
        ['target' => $target, 'production' => $card] = $this->pilot();
        $url = $this->url($target->id, strtolower((string) Str::ulid()));
        $foreign = Card::factory()->create();
        $this->postJson($url, ['kind' => 'practice', 'cardId' => $foreign->id])->assertNotFound();
        $card->study_status = CardStudyStatus::Suspended;
        $card->saveOrFail();
        $this->postJson($url, ['kind' => 'practice', 'cardId' => $card->id])->assertConflict();
        $this->postJson($url, ['kind' => 'practice', 'cardId' => 'invalid'])->assertUnprocessable();
        $this->assertDatabaseCount('cloze_exposure_events', 0);
        $this->assertDatabaseCount('cloze_pilot_attempts', 0);
    }

    public function test_undo_preserves_all_immutable_exposures(): void
    {
        ['target' => $target] = $this->pilot();
        $attempt = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $this->actOnPilot($target->id, $attempt['id'], 'good')->assertOk();
        $events = DB::table('cloze_exposure_events')->orderBy('id')->get();
        $this->assertCount(3, $events);
        $this->deleteJson('/api/card-review-events/'.$attempt['id'])->assertOk();
        $this->assertEquals($events, DB::table('cloze_exposure_events')->orderBy('id')->get());
        $this->assertDatabaseCount('card_review_events', 0);
    }

    public function test_a_voluntary_production_context_does_not_take_over_the_normal_review(): void
    {
        ['target' => $target, 'production' => $card, 'definition' => $definition] = $this->pilot();
        $id = strtolower((string) Str::ulid());
        $context = $definition['contexts'][1]['id'];
        $this->postJson($this->url($target->id, $id), ['kind' => 'practice', 'cardId' => $card->id, 'contextId' => $context])
            ->assertOk()->assertJsonPath('attempt.contextId', $context);
        $this->assertNull($target->fresh()->production_activated_at);
        $this->postJson('/api/study/cloze-pilot/'.$target->id.'/begin')->assertOk()->assertJsonPath('attempt', null);
        $this->travel(25)->hours();
        $this->assertNotSame($id, $this->beginPilot($target->id)['id']);
    }

    public function test_backfill_preserves_only_the_known_latest_exposure(): void
    {
        ['target' => $target] = $this->pilot();
        $attempt = $this->beginPilot($target->id);
        $this->actOnPilot($target->id, $attempt['id'], 'reveal')->assertOk();
        $migration = require database_path('migrations/2026_12_07_010000_create_cloze_exposure_events.php');
        $migration->down();
        DB::table('cloze_pilot_attempts')->where('id', $attempt['id'])->update(['created_at' => null]);
        $migration->up();
        $this->assertDatabaseCount('cloze_exposure_events', 1);
        $event = DB::table('cloze_exposure_events')->first();
        $this->assertSame('legacy', $event->kind);
        $this->assertSame($attempt['id'], $event->attempt_id);
        $this->assertSame(ClozePilotAttempt::findOrFail($attempt['id'])->exposed_at->toJSON(), Carbon::parse($event->occurred_at, 'UTC')->toJSON());
    }

    public function test_invalid_context_choices_and_foreign_targets_record_nothing(): void
    {
        ['target' => $target, 'production' => $card, 'recognition' => $sibling, 'definition' => $definition] = $this->pilot();
        $context = $definition['contexts'][0]['id'];
        $url = $this->url($target->id, strtolower((string) Str::ulid()));
        $this->postJson($url, ['kind' => 'practice', 'cardId' => $sibling->id, 'contextId' => $context])->assertNotFound();
        DB::table('cloze_pilot_contexts')->where('id', $context)->update(['disabled_at' => now()]);
        $this->postJson($url, ['kind' => 'practice', 'cardId' => $card->id, 'contextId' => $context])->assertNotFound();
        $this->postJson($url, ['kind' => 'practice', 'contextId' => (string) Str::ulid()])->assertNotFound();
        $this->actingAs(User::factory()->create());
        $this->postJson($url, ['kind' => 'preview'])->assertNotFound();
        $this->assertDatabaseCount('cloze_exposure_events', 0);
    }

    private function url(string $target, string $activity): string
    {
        return '/api/study/cloze-pilot/'.$target.'/activities/'.$activity;
    }
}
