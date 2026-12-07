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

class ClozeInitialLearningMigrationTest extends TestCase
{
    #[DataProvider('grammars')]
    public function test_real_migration_adds_a_defaulted_server_flag_and_can_roll_back(string $connectionClass, string $grammarClass): void
    {
        $connection = new $connectionClass(new PDO('sqlite::memory:'), 'test');
        $connection->setSchemaGrammar(new $grammarClass($connection));
        Schema::swap($connection->getSchemaBuilder());
        $migration = require database_path('migrations/2026_12_07_050000_add_cloze_initial_learning.php');
        $create = $connection->pretend(fn () => $migration->up());
        $drop = $connection->pretend(fn () => $migration->down());
        $sql = implode("\n", array_column($create, 'query'));
        $this->assertStringContainsString('initial_learning', $sql);
        $this->assertStringContainsString('default', $sql);
        $this->assertStringContainsString('initial_learning', $drop[0]['query']);
        $this->assertStringContainsString('drop', $drop[0]['query']);
    }

    public static function grammars(): array
    {
        return [
            'mysql' => [MySqlConnection::class, MySqlGrammar::class],
            'postgres' => [PostgresConnection::class, PostgresGrammar::class],
        ];
    }
}
