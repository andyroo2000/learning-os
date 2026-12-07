<?php

namespace Tests\Unit\Study;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Database\Schema\Grammars\PostgresGrammar;
use Illuminate\Support\Facades\Schema;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ClozePilotMigrationTest extends TestCase
{
    #[DataProvider('grammars')]
    public function test_real_migration_and_rollback_compile_with_short_index_names(string $connectionClass, string $grammarClass): void
    {
        $connection = new $connectionClass(new PDO('sqlite::memory:'), 'test');
        $connection->setSchemaGrammar(new $grammarClass($connection));
        Schema::swap($connection->getSchemaBuilder());
        $migration = require database_path('migrations/2026_12_06_120000_create_cloze_pilot_tables.php');
        $create = $connection->pretend(fn () => $migration->up());
        $drop = $connection->pretend(fn () => $migration->down());
        $sql = implode("\n", array_column($create, 'query'));
        $this->assertStringContainsString('cloze_pilot_targets_production_card_id_unique', $sql);
        $this->assertStringContainsString('cloze_pilot_attempts_target_id_card_id_exposed_at_index', $sql);
        $this->assertStringContainsString('cloze_pilot_attempts', $drop[0]['query']);
        $this->assertStringContainsString('cloze_pilot_targets', $drop[count($drop) - 1]['query']);
        preg_match_all('/["`]([^"`]+(?:index|foreign|unique))["`]/', $sql, $names);
        foreach ($names[1] as $name) {
            $this->assertLessThanOrEqual(63, strlen($name));
        }
    }

    public static function grammars(): array
    {
        return [
            'mysql' => [MySqlConnection::class, MySqlGrammar::class],
            'postgres' => [PostgresConnection::class, PostgresGrammar::class],
        ];
    }
}
