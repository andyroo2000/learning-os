<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Enums\CardSourceKind;
use App\Domain\Flashcards\Enums\CardStudyStatus;
use App\Domain\Study\Actions\SaveStudyPileAction;
use App\Domain\Study\ClozeIntroduction\ClozeLessonScopeInput;
use App\Domain\Study\Models\CardIntroductionCohort;
use App\Domain\Study\Models\StudySettings;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozeLessonScopeAuthorizationTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_explicit_owned_pile_can_introduce_when_the_global_lane_is_disabled(): void
    {
        $f = $this->prepared();
        $this->postJson($f['reserve'], ['cardId' => $f['production']->id])->assertConflict();
        $this->postJson($f['begin'], ['cardId' => $f['production']->id, 'lesson' => true])->assertConflict();
        $scope = ['pileId' => ' '.strtoupper($f['pile']->id).' '];
        $this->withoutMiddleware(TrimStrings::class);
        $first = $this->postJson($f['reserve'], ['cardId' => $f['production']->id, 'scope' => $scope])->assertOk()->json();
        $this->postJson($f['begin'], ['cardId' => $f['production']->id, 'lesson' => true, 'scope' => $scope])->assertOk()->assertJsonPath('attempt.initialLearning', true);
        // Scope authorizes the initial reservation; retries return its original card/lease identity.
        $this->postJson($f['reserve'], ['cardId' => $f['production']->id])->assertOk()->assertExactJson($first);
        $foreign = ['cohortId' => $this->cohort(User::factory()->create()->id)->id];
        $this->postJson($f['reserve'], ['cardId' => $f['production']->id, 'scope' => $foreign])->assertOk()->assertExactJson($first);
        $this->postJson($f['reserve'], ['cardId' => $f['production']->id, 'scope' => null])->assertUnprocessable();
        $this->postJson($f['begin'], ['cardId' => $f['production']->id, 'lesson' => true, 'scope' => $foreign])->assertOk()->assertJsonPath('attempt.initialLearning', true);
        $this->assertDatabaseCount('cloze_introduction_reservations', 1);
        $this->assertNull($f['production']->fresh()->introduced_at);
    }

    public function test_cohort_membership_and_source_activity_still_control_introductions(): void
    {
        $f = $this->prepared();
        $cohort = $this->cohort($f['user']->id);
        $scope = ['cohortId' => strtoupper($cohort->id)];
        $this->postJson($f['reserve'], ['cardId' => $f['production']->id, 'scope' => $scope])->assertConflict();
        $f['production']->forceFill(['introduction_cohort_id' => $cohort->id])->saveOrFail();
        $f['pile']->forceFill(['is_active' => false])->saveOrFail();
        $this->postJson($f['reserve'], ['cardId' => $f['production']->id, 'scope' => $scope])->assertConflict();
        $f['pile']->forceFill(['is_active' => true])->saveOrFail();
        $f['production']->forceFill(['introduction_available_at' => now()->addDay()])->saveOrFail();
        $this->postJson($f['reserve'], ['cardId' => $f['production']->id, 'scope' => $scope])->assertConflict();
        $f['production']->forceFill(['introduction_available_at' => null])->saveOrFail();
        $this->postJson($f['reserve'], ['cardId' => $f['production']->id, 'scope' => $scope])->assertOk();
        $this->postJson($f['begin'], ['cardId' => $f['production']->id, 'lesson' => true, 'scope' => $scope])->assertOk()->assertJsonPath('attempt.initialLearning', true);
    }

    public function test_foreign_piles_and_cohorts_stay_hidden(): void
    {
        $f = $this->prepared();
        $other = User::factory()->create();
        $pile = app(SaveStudyPileAction::class)->handle($other->id, $this->id(), ['title' => 'Foreign', 'is_active' => true]);
        foreach ([['pileId' => $pile->id], ['cohortId' => $this->cohort($other->id)->id]] as $scope) {
            $this->postJson($f['reserve'], ['cardId' => $f['production']->id, 'scope' => $scope])->assertNotFound();
            $this->postJson($f['begin'], ['cardId' => $f['production']->id, 'lesson' => true, 'scope' => $scope])->assertNotFound();
        }
        $this->assertDatabaseCount('cloze_introduction_reservations', 0);
        $this->assertDatabaseCount('cloze_pilot_attempts', 0);
    }

    public function test_invalid_scope_shapes_are_rejected_without_side_effects(): void
    {
        $f = $this->prepared();
        foreach ([null, 'pile', ['pileId' => []], ['cohortId' => false], ['pileId' => 'bad'], ['extra' => 'value'],
            ['pileId' => $f['pile']->id, 'cohortId' => $this->id()]] as $scope) {
            $this->postJson($f['reserve'], ['cardId' => $f['production']->id, 'scope' => $scope])->assertUnprocessable();
            $this->postJson($f['begin'], ['cardId' => $f['production']->id, 'lesson' => true, 'scope' => $scope])->assertUnprocessable();
        }
        $this->assertDatabaseCount('cloze_introduction_reservations', 0);
        $this->assertDatabaseCount('cloze_pilot_attempts', 0);
    }

    public function test_direct_scope_input_preserves_invalid_types_and_normalizes_identifiers(): void
    {
        $id = $this->id();
        $this->assertSame(['cohortId' => $id], ClozeLessonScopeInput::validate(['cohortId' => ' '.strtoupper($id).' ']));
        $this->assertSame(['pileId' => 'learn-soon'], ClozeLessonScopeInput::validate(['pileId' => ' LEARN-SOON ']));
        $this->assertSame([], ClozeLessonScopeInput::validate([]));
        $this->expectException(ValidationException::class);
        ClozeLessonScopeInput::validate(null);
    }

    public function test_mature_lesson_keeps_its_error_reason_and_regular_reviews_ignore_scope(): void
    {
        $f = $this->prepared();
        $f['production']->forceFill(['study_status' => CardStudyStatus::Review, 'introduced_at' => now()->subDay(),
            'due_at' => now(), 'new_queue_position' => null])->saveOrFail();
        $this->postJson($f['begin'], ['cardId' => $f['production']->id, 'lesson' => true])
            ->assertConflict()->assertJsonPath('reason', 'lesson_requires_new_card');
        $foreign = ['cohortId' => $this->cohort(User::factory()->create()->id)->id];
        $this->postJson($f['begin'], ['cardId' => $f['production']->id, 'scope' => $foreign])
            ->assertOk()->assertJsonPath('attempt.initialLearning', false);
    }

    public function test_virtual_piles_require_membership_and_a_queue_position(): void
    {
        $f = $this->prepared();
        foreach (['uncategorized', 'learn-soon'] as $pileId) {
            $this->postJson($f['reserve'], ['cardId' => $f['production']->id, 'scope' => ['pileId' => $pileId]])->assertConflict();
        }
        $f['production']->forceFill(['book_pile_id' => null, 'learn_soon' => true, 'new_queue_position' => null])->saveOrFail();
        $this->postJson($f['reserve'], ['cardId' => $f['production']->id, 'scope' => ['pileId' => 'learn-soon']])->assertConflict();
        $f['production']->forceFill(['new_queue_position' => 0])->saveOrFail();
        $this->postJson($f['reserve'], ['cardId' => $f['production']->id, 'scope' => ['pileId' => 'learn-soon']])->assertOk();
        $this->postJson($f['begin'], ['cardId' => $f['production']->id, 'lesson' => true, 'scope' => ['pileId' => 'uncategorized']])->assertOk();
        $this->assertNull($f['production']->fresh()->introduced_at);
    }

    private function prepared(): array
    {
        $f = $this->pilot();
        $pile = app(SaveStudyPileAction::class)->handle($f['user']->id, $this->id(), ['title' => 'Quartet', 'is_active' => true]);
        $f['production']->forceFill(['new_queue_position' => 0, 'book_pile_id' => $pile->id])->saveOrFail();
        StudySettings::factory()->for($f['user'])->create(['standard_lane_weight' => 0]);
        $base = '/api/study/cloze-pilot/'.$f['target']->id;
        $lease = $base.'/offline/'.$this->id();
        $this->postJson($lease)->assertOk();

        return [...$f, 'pile' => $pile, 'reserve' => $lease.'/introductions/'.$this->id(), 'begin' => $base.'/begin'];
    }

    private function cohort(int $userId): CardIntroductionCohort
    {
        $cohort = new CardIntroductionCohort;
        $cohort->forceFill(['id' => $this->id(), 'user_id' => $userId, 'source_kind' => CardSourceKind::LessonFollowup, 'label' => 'Tutor'])->saveOrFail();

        return $cohort;
    }

    private function id(): string
    {
        return strtolower((string) Str::ulid());
    }
}
