<?php

namespace Tests\Feature\Study;

use App\Domain\Flashcards\Models\Card;
use App\Domain\Study\ClozePilot\ClozePilotAttempt;
use App\Domain\Study\ClozePilot\ClozePilotConflict;
use App\Domain\Study\ClozePilot\ClozePilotContext;
use App\Domain\Study\ClozePilot\ClozePilotDefinition;
use App\Domain\Study\ClozePilot\ClozePilotTarget;
use App\Domain\Study\ClozePilot\EnrollClozePilot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozePilotEnrollmentTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_mismatching_furigana_and_multiple_blanks_cannot_be_published(): void
    {
        ['definition' => $definition] = $this->pilot();
        $definition['contexts'][0]['reading'] = '違う文';
        $this->expectException(ValidationException::class);
        ClozePilotDefinition::validate($definition);
    }

    public function test_multiple_blanks_are_rejected(): void
    {
        ['definition' => $definition] = $this->pilot();
        $definition['contexts'][0]['cloze_text'] .= '{{c1::別}}';
        $this->expectException(ValidationException::class);
        ClozePilotDefinition::validate($definition);
    }

    public function test_reimporting_a_changed_definition_cannot_replace_frozen_contexts(): void
    {
        ['definition' => $definition, 'user' => $user] = $this->pilot();
        $definition['sense'] = 'another sense';
        $this->expectException(ClozePilotConflict::class);
        app(EnrollClozePilot::class)->handle($user->id, $definition);
    }

    public function test_state_and_context_fields_are_server_owned(): void
    {
        $this->assertFalse((new Card)->isFillable('cloze_pilot_target_id'));
        foreach ([new ClozePilotTarget, new ClozePilotContext, new ClozePilotAttempt] as $model) {
            $this->assertSame(['*'], $model->getGuarded());
        }
    }

    public function test_sqlite_rollback_removes_only_the_additive_schema(): void
    {
        $this->pilot();
        $paths = glob(database_path('migrations/2026_12_06_*cloze*.php'));
        rsort($paths);
        $migrations = array_map(fn (string $path) => require $path, $paths);
        foreach ($migrations as $migration) {
            $migration->down();
        }
        $this->assertDatabaseCount('cards', 2);
        $this->assertFalse(Schema::hasColumn('cards', 'cloze_pilot_target_id'));
        foreach (array_reverse($migrations) as $migration) {
            $migration->up();
        }
        $this->assertDatabaseCount('cloze_pilot_targets', 0);
    }
}
