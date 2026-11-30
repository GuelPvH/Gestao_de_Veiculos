<?php

namespace App\Database;

use Illuminate\Database\Connectors\MySqlConnector;
use PDO;

class PersistentMySqlConnector extends MySqlConnector
{
    public static function initCommandOption(): int
    {
        return (int) constant(PHP_VERSION_ID >= 80400 ? 'Pdo\\Mysql::ATTR_INIT_COMMAND' : 'PDO::MYSQL_ATTR_INIT_COMMAND');
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function initializationCommand(array $config): ?string
    {
        $charset = $config['charset'] ?? null;
        $collation = $config['collation'] ?? null;
        if (! is_string($charset) || ! is_string($collation)
            || ! preg_match('/\A[a-z0-9_]+\z/i', $charset) || ! preg_match('/\A[a-z0-9_]+\z/i', $collation)
            || ($config['timezone'] ?? null) !== '+00:00' || ($config['strict'] ?? null) !== true
            || isset($config['modes']) || isset($config['version'])) {
            return null;
        }

        return "SET NAMES '$charset' COLLATE '$collation', time_zone='+00:00', "
            ."SESSION sql_mode='ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'";
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function getDsn(array $config): string
    {
        $dsn = parent::getDsn($config);
        $charset = $config['charset'] ?? null;

        // PDO também precisa conhecer o charset ao escapar parâmetros em modo emulado.
        return is_string($charset) && preg_match('/\A[a-z0-9_]+\z/i', $charset) ? $dsn.';charset='.$charset : $dsn;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return void
     */
    protected function configureConnection(PDO $connection, array $config)
    {
        $options = $this->getOptions($config);
        if (! empty($options[PDO::ATTR_PERSISTENT]) && ! isset($config['isolation_level'])) {
            $init = self::initializationCommand($config);
            if ($init !== null && ($options[self::initCommandOption()] ?? null) === $init) {
                return;
            }
        }

        // O modo estrito do conector MariaDB é o mesmo do MySQL a partir desta versão.
        if (($config['driver'] ?? null) === 'mariadb') {
            $config['version'] = '8.0.11';
        }
        parent::configureConnection($connection, $config);
    }
}
