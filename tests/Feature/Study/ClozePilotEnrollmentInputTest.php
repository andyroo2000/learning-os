<?php

namespace Tests\Feature\Study;

use App\Domain\Study\ClozePilot\EnrollClozePilot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ClozePilotFixture;
use Tests\TestCase;

class ClozePilotEnrollmentInputTest extends TestCase
{
    use ClozePilotFixture, RefreshDatabase;

    public function test_context_ids_cannot_be_reused_for_another_target(): void
    {
        ['definition' => $definition, 'user' => $user] = $this->pilot();
        $definition['id'] = strtolower((string) Str::ulid());
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Choose unused context IDs.');
        app(EnrollClozePilot::class)->handle($user->id, $definition);
    }

    public function test_command_reports_non_object_and_malformed_json_without_a_type_error(): void
    {
        ['user' => $user] = $this->pilot();
        $path = tempnam(sys_get_temp_dir(), 'cloze-input-');
        try {
            foreach (['null', 'false', '42', '[]', '"text"', '{'] as $json) {
                file_put_contents($path, $json);
                $this->artisan('study:cloze-pilot', ['userId' => $user->id, 'definition' => $path])->assertFailed();
            }
        } finally {
            unlink($path);
        }
    }

    public function test_command_reports_unknown_user_before_opening_definition(): void
    {
        $this->artisan('study:cloze-pilot', ['userId' => 999999, 'definition' => '/missing.json'])
            ->expectsOutputToContain('selected id is invalid')->assertFailed();
    }
}
