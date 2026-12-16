<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\RoutingKitSchema;

use function getenv;
use function is_string;

/**
 * Database of the Doctrine backend tests: a SQLite file by default, or the server named by ROUTING_KIT_TEST_DATABASE_URL
 * (the "Databases" CI job: MySQL, MariaDB, PostgreSQL). Every test starts from fresh tables.
 */
final class TestDatabase
{
    public const ENV = 'ROUTING_KIT_TEST_DATABASE_URL';

    /**
     * @return array<string, mixed> DBAL connection parameters shared by every connection of one test (two kernels…)
     */
    public static function params(string $sqliteFile): array
    {
        $url = getenv(self::ENV);
        if (is_string($url) && $url !== '') {
            return (new DsnParser(['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql', 'postgresql' => 'pdo_pgsql', 'pgsql' => 'pdo_pgsql']))->parse($url);
        }

        return ['driver' => 'pdo_sqlite', 'path' => $sqliteFile];
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function connect(array $params): Connection
    {
        /* @phpstan-ignore argument.type */
        return DriverManager::getConnection($params);
    }

    /**
     * A connection on fresh tables.
     */
    public static function fresh(string $sqliteFile, RoutingKitSchema $schema = new RoutingKitSchema()): Connection
    {
        $connection = self::connect(self::params($sqliteFile));
        $manager    = $connection->createSchemaManager();
        foreach ($schema->tables() as $table) {
            if ($manager->tablesExist([$table])) {
                $connection->executeStatement('DROP TABLE ' . $table);
            }
        }
        $schema->createMissingTables($connection);

        return $connection;
    }
}
