<?php

namespace Tests\Unit\Journal;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Database\Schema\Grammars\PostgresGrammar;
use Illuminate\Database\Schema\Grammars\SQLiteGrammar;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Schema;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class JournalTutorMigrationTest extends TestCase
{
    #[DataProvider('grammars')]
    public function test_actual_migration_and_rollback_compile_for_each_database(string $connectionClass, string $grammarClass): void
    {
        // SQLite PDO is only a compile-time stand-in; no dialect-specific SQL is executed.
        $connection = new $connectionClass(new PDO('sqlite::memory:'), 'test');
        $connection->setSchemaGrammar(new $grammarClass($connection));
        Schema::swap($connection->getSchemaBuilder());
        $migration = require database_path('migrations/2026_11_12_234000_create_journal_tutor_preferences.php');
        $create = $connection->pretend(fn () => $migration->up());
        $drop = $connection->pretend(fn () => $migration->down());
        $sql = strtolower(str_replace(['"', '`'], '', implode("\n", array_column($create, 'query'))));

        $this->assertStringContainsString('create table journal_tutor_preferences', $sql);
        $this->assertStringContainsString('on delete cascade', $sql);
        $this->assertStringContainsString('primary key', $sql);
        $this->assertCount(1, $drop);
        $this->assertStringContainsString('drop table if exists', strtolower($drop[0]['query']));
        $this->assertStringContainsString('journal_tutor_preferences', $drop[0]['query']);
    }

    #[DataProvider('grammars')]
    public function test_feedback_level_has_a_portable_default_and_rollback(string $connectionClass, string $grammarClass): void
    {
        $connection = new $connectionClass(new PDO('sqlite::memory:'), 'test');
        $connection->setSchemaGrammar(new $grammarClass($connection));
        Schema::swap($connection->getSchemaBuilder());
        $migration = require database_path('migrations/2026_12_13_000000_add_feedback_level_to_journal_tutor_preferences.php');
        $add = $connection->pretend(fn () => $migration->up());
        $drop = $connection->pretend(fn () => $migration->down());

        $this->assertStringContainsString('feedback_level', $add[0]['query']);
        $this->assertStringContainsString("default 'balanced'", strtolower($add[0]['query']));
        $this->assertStringContainsString('drop', strtolower($drop[0]['query']));
        $this->assertStringContainsString('feedback_level', $drop[0]['query']);
    }

    public function test_existing_tutor_survives_up_and_down(): void
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'), 'test');
        Schema::swap($connection->getSchemaBuilder());
        $create = require database_path('migrations/2026_11_12_234000_create_journal_tutor_preferences.php');
        $migration = require database_path('migrations/2026_12_13_000000_add_feedback_level_to_journal_tutor_preferences.php');
        $create->up();
        $preferences = $connection->table('journal_tutor_preferences');
        $preferences->insert(['user_id' => 1, 'tutor_id' => 'ren']);
        $migration->up();
        $this->assertSame('balanced', $preferences->value('feedback_level'));
        $migration->down();
        $this->assertFalse(Schema::hasColumn('journal_tutor_preferences', 'feedback_level'));
        $this->assertSame('ren', $preferences->value('tutor_id'));
    }

    public static function grammars(): array
    {
        return [
            'sqlite' => [SQLiteConnection::class, SQLiteGrammar::class],
            'mysql' => [MySqlConnection::class, MySqlGrammar::class],
            'postgres' => [PostgresConnection::class, PostgresGrammar::class],
        ];
    }
}
