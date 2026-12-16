<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Infrastructure\VersionMarker;

use Doctrine\DBAL\Connection;
use Nowo\RoutingKitBundle\Application\Port\SharedVersionMarkerInterface;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\PlatformUpsert;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\RoutingKitSchema;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;

use function array_key_exists;
use function bin2hex;
use function is_string;
use function random_bytes;

/**
 * {@see SharedVersionMarkerInterface} on a database row (`routing_kit_version`, one row per marker name), read with one
 * primary-key query per call. Shared by every host that uses the same database; prefer the cache pool adapter when the
 * extra query per request matters.
 *
 * publish() is one upsert statement in the bundle's transaction runner ({@see PlatformUpsert}: `ON CONFLICT DO UPDATE`
 * on PostgreSQL / SQLite, `ON DUPLICATE KEY UPDATE` on MySQL / MariaDB), so a concurrent first publish never aborts the
 * transaction. A lock conflict surfaces as a TransientStorageFailure. Stateless.
 */
final readonly class DoctrineVersionMarker implements SharedVersionMarkerInterface
{
    private TransactionRunnerInterface $runner;

    public function __construct(
        private Connection $connection,
        private RoutingKitSchema $schema = new RoutingKitSchema(),
        ?TransactionRunnerInterface $runner = null,
    ) {
        $this->runner = $runner ?? DoctrineTransactionRunner::forConnection($connection);
    }

    public function current(string $name): ?string
    {
        $value = $this->connection->fetchOne('SELECT version FROM ' . $this->schema->versionTable() . ' WHERE name = ?', [$name]);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * One query for every name (the table holds one row per marker).
     */
    public function currentAll(array $names): array
    {
        $versions = [];
        foreach ($names as $name) {
            $versions[$name] = null;
        }

        foreach ($this->connection->fetchAllAssociative('SELECT name, version FROM ' . $this->schema->versionTable()) as $row) {
            $name    = $row['name'] ?? null;
            $version = $row['version'] ?? null;
            if (is_string($name) && array_key_exists($name, $versions) && is_string($version) && $version !== '') {
                $versions[$name] = $version;
            }
        }

        return $versions;
    }

    public function publish(string $name): string
    {
        $version = bin2hex(random_bytes(16));
        $table   = $this->schema->versionTable();

        $this->runner->run(function () use ($table, $name, $version): void {
            PlatformUpsert::execute($this->connection, $table, ['name' => $name], ['version' => $version]);
        });

        return $version;
    }
}
