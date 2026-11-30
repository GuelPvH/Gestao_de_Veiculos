<?php

namespace Tests\Unit;

use App\Database\PersistentMySqlConnector;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PersistentMySqlConnectorTest extends TestCase
{
    #[DataProvider('connectionOptions')]
    public function test_connection_setup_only_skips_settings_already_in_the_persistent_init_command(bool $persistent, bool $init, array $overrides, array $expected): void
    {
        if (! extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('PDO MySQL não está instalado.');
        }

        $config = [
            'driver' => 'mariadb',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'timezone' => '+00:00',
            'strict' => true,
        ];
        $command = PersistentMySqlConnector::initializationCommand($config);
        $this->assertNotNull($command);
        $config['options'][PDO::ATTR_PERSISTENT] = $persistent;
        if ($init) {
            $config['options'][PersistentMySqlConnector::initCommandOption()] = $command;
        }

        $statements = [];
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->exactly(count($expected)))->method('exec')->willReturnCallback(function (string $sql) use (&$statements): int {
            $statements[] = $sql;

            return 0;
        });
        (new class extends PersistentMySqlConnector
        {
            public function applySettings(PDO $pdo, array $config): void
            {
                $this->configureConnection($pdo, $config);
            }
        })->applySettings($pdo, array_replace($config, $overrides));

        $this->assertSame($expected, $statements);
    }

    public static function connectionOptions(): array
    {
        $set = "SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci', time_zone='+00:00', SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';";

        return [
            'persistent with matching init' => [true, true, [], []],
            'persistent without init' => [true, false, [], [$set]],
            'non-persistent with init' => [false, true, [], [$set]],
            'transaction isolation' => [true, true, ['isolation_level' => 'READ COMMITTED'], ['SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED;', $set]],
            'timezone override' => [true, true, ['timezone' => '-04:00'], [str_replace('+00:00', '-04:00', $set)]],
        ];
    }
}
