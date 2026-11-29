<?php

namespace Tests\Feature\JournalPractice;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PracticeMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_sqlite_rollback_and_reapply(): void
    {
        $migration = $this->migration();
        $migration->down();
        $this->assertFalse(Schema::hasTable('journal_practice_operations'));
        $this->assertFalse(Schema::hasTable('journal_practice_sessions'));
        $migration->up();
        $this->assertTrue(Schema::hasColumns('journal_practice_operations', ['attempt', 'repairs', 'input']));
        $this->assertTrue(Schema::hasColumns('journal_practice_sessions', ['analysis_id', 'version', 'pending_id']));
    }

    #[DataProvider('connections')]
    public function test_real_migration_uses_portable_foreign_keys_indexes_and_rollback(string $class): void
    {
        $connection = new $class(new PDO('sqlite::memory:'));
        $connection->useDefaultSchemaGrammar();
        $sql = [];
        foreach (['journal_practice_sessions', 'journal_practice_operations'] as $table) {
            Schema::shouldReceive('create')->once()->with($table, \Mockery::on(function ($callback) use ($connection, $table, &$sql) {
                $blueprint = new Blueprint($connection, $table);
                $blueprint->create();
                $callback($blueprint);
                $sql[$table] = str_replace(['"', '`'], '', strtolower(implode(';', $blueprint->toSql())));

                return true;
            }));
        }
        Schema::shouldReceive('dropIfExists')->once()->with('journal_practice_operations')->ordered();
        Schema::shouldReceive('dropIfExists')->once()->with('journal_practice_sessions')->ordered();
        $this->migration()->up();
        $this->migration()->down();
        $this->assertStringContainsString('references journal_analyses (id) on delete cascade', $sql['journal_practice_sessions']);
        $this->assertStringContainsString('references journal_practice_sessions (id) on delete cascade', $sql['journal_practice_operations']);
        $this->assertStringContainsString('(user_id, entry_id)', $sql['journal_practice_sessions']);
        $this->assertStringContainsString('(session_id, created_at)', $sql['journal_practice_operations']);
        $this->assertStringContainsString('journal_practice_sessions_analysis_id_unique', $sql['journal_practice_sessions']);
        preg_match_all('/journal_practice_[a-z_]+(?:index|foreign|unique)/', implode(';', $sql), $names);
        foreach ($names[0] as $name) {
            $this->assertLessThanOrEqual(63, strlen($name));
        }
    }

    public static function connections(): array
    {
        return [[PostgresConnection::class], [MySqlConnection::class]];
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_11_29_180000_create_journal_practice_tables.php');
    }
}
