<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Infrastructure\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function count;
use function implode;
use function str_repeat;
use function substr;

/**
 * Insert-or-update of one row by its key in a single statement (REQ-RUNTIME-003), so a concurrent first write never
 * aborts the surrounding transaction (PostgreSQL refuses every statement after a failed INSERT, 25P02):
 *
 * - PostgreSQL and SQLite: `INSERT … ON CONFLICT (key) DO UPDATE SET … = EXCLUDED.…`;
 * - MySQL / MariaDB: `INSERT … ON DUPLICATE KEY UPDATE … = ?`;
 * - any other platform: UPDATE, then an INSERT inside a savepoint whose duplicate-key failure is rolled back to the
 *   savepoint and becomes the UPDATE.
 *
 * Column names are the bundle's own constants, never user input. Stateless.
 *
 * @internal
 */
final class PlatformUpsert
{
    private const SAVEPOINT = 'nowo_routing_kit_upsert';

    /**
     * @param array<string, int|string> $key column => value of the primary / unique key
     * @param array<string, int|string> $values the other columns
     */
    public static function execute(Connection $connection, string $table, array $key, array $values): void
    {
        $platform = $connection->getDatabasePlatform();
        $columns  = array_merge(array_keys($key), array_keys($values));
        $params   = array_merge(array_values($key), array_values($values));
        $insert   = 'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES (' . substr(str_repeat('?, ', count($columns)), 0, -2) . ')';

        if ($platform instanceof PostgreSQLPlatform || $platform instanceof SQLitePlatform) {
            $set = implode(', ', array_map(static fn (string $column): string => $column . ' = EXCLUDED.' . $column, array_keys($values)));
            $connection->executeStatement($insert . ' ON CONFLICT (' . implode(', ', array_keys($key)) . ') DO UPDATE SET ' . $set, $params);

            return;
        }

        if ($platform instanceof AbstractMySQLPlatform) {
            $set = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($values)));
            $connection->executeStatement($insert . ' ON DUPLICATE KEY UPDATE ' . $set, array_merge($params, array_values($values)));

            return;
        }

        self::updateThenInsert($connection, $table, $key, $values, $insert, $params);
    }

    /**
     * @param array<string, int|string> $key
     * @param array<string, int|string> $values
     * @param list<int|string> $params
     */
    private static function updateThenInsert(Connection $connection, string $table, array $key, array $values, string $insert, array $params): void
    {
        $set          = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($values)));
        $where        = implode(' AND ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($key)));
        $update       = 'UPDATE ' . $table . ' SET ' . $set . ' WHERE ' . $where;
        $updateParams = array_merge(array_values($values), array_values($key));

        if ($connection->executeStatement($update, $updateParams) > 0) {
            return;
        }

        $savepoint = $connection->isTransactionActive() && $connection->getDatabasePlatform()->supportsSavepoints();
        if ($savepoint) {
            $connection->createSavepoint(self::SAVEPOINT);
        }

        try {
            $connection->executeStatement($insert, $params);
            if ($savepoint) {
                $connection->releaseSavepoint(self::SAVEPOINT);
            }
        } catch (UniqueConstraintViolationException) {
            // Inserted by a concurrent first write: this one wins with the UPDATE.
            if ($savepoint) {
                $connection->rollbackSavepoint(self::SAVEPOINT);
            }
            $connection->executeStatement($update, $updateParams);
        }
    }
}
