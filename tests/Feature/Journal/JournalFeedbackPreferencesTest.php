<?php

namespace Tests\Feature\Journal;

use App\Domain\Journal\Actions\SaveJournalTutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class JournalFeedbackPreferencesTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/journal/tutor';

    public function test_level_only_and_legacy_saves_preserve_each_other_and_are_private(): void
    {
        $user = $this->signIn();
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.feedbackLevel', 'balanced');
        $this->assertDatabaseCount('journal_tutor_preferences', 0);
        $this->putJson(self::URL, ['feedbackLevel' => 'gentle'])->assertOk()
            ->assertJsonPath('data.selectedId', 'hana')->assertJsonPath('data.feedbackLevel', 'gentle');
        $this->putJson(self::URL, ['tutorId' => 'ren'])->assertOk()->assertJsonPath('data.feedbackLevel', 'gentle');
        $this->putJson(self::URL, ['feedbackLevel' => 'thorough'])->assertOk()->assertJsonPath('data.selectedId', 'ren');
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.feedbackLevel', 'thorough');
        $this->signIn();
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.feedbackLevel', 'balanced');
        $this->putJson(self::URL, ['user_id' => $user->id, 'tutorId' => 'hana', 'feedbackLevel' => 'balanced'])->assertOk();
        $this->assertDatabaseHas('journal_tutor_preferences', ['user_id' => $user->id, 'tutor_id' => 'ren', 'feedback_level' => 'thorough']);
    }

    public function test_tutor_first_defaults_to_balanced_and_combined_changes_are_saved_together(): void
    {
        $this->signIn();
        $this->putJson(self::URL, ['tutorId' => 'ren'])->assertOk()->assertJsonPath('data.feedbackLevel', 'balanced');
        $this->putJson(self::URL, ['tutorId' => 'hana', 'feedbackLevel' => 'gentle'])->assertOk()
            ->assertJsonPath('data.selectedId', 'hana')->assertJsonPath('data.feedbackLevel', 'gentle');
        $this->putJson(self::URL, ['feedbackLevel' => 'balanced'])->assertOk()->assertJsonPath('data.feedbackLevel', 'balanced');
        $this->assertDatabaseCount('journal_tutor_preferences', 1);
    }

    #[DataProvider('invalidChanges')]
    public function test_invalid_updates_are_atomic_over_http_and_in_the_action(array $input): void
    {
        $user = $this->signIn();
        $save = app(SaveJournalTutor::class);
        $save->handle($user->id, ['tutorId' => 'ren', 'feedbackLevel' => 'gentle']);
        $this->putJson(self::URL, $input)->assertUnprocessable();
        try {
            $save->handle($user->id, $input);
            $this->fail('Invalid preferences were accepted.');
        } catch (ValidationException $error) {
            $this->assertNotEmpty($error->errors());
        }
        $this->assertDatabaseHas('journal_tutor_preferences', ['user_id' => $user->id, 'tutor_id' => 'ren', 'feedback_level' => 'gentle']);
    }

    public static function invalidChanges(): array
    {
        return [
            [[]], [['feedback_level' => 'thorough']], [['feedbackLevel' => 'N2']],
            [['feedbackLevel' => ['gentle']]], [['feedbackLevel' => true]], [['feedbackLevel' => 0]],
            [['tutorId' => 'hana', 'feedbackLevel' => null]], [['tutorId' => 'hana', 'feedbackLevel' => '']],
            [['tutorId' => 'invalid', 'feedbackLevel' => 'balanced']], [['tutorId' => '', 'feedbackLevel' => 'thorough']],
        ];
    }
}
