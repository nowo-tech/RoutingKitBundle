<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Infrastructure\VersionMarker;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nowo\RoutingKitBundle\Application\Port\SharedVersionMarkerInterface;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\RoutingKitSchema;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;

use function bin2hex;
use function is_string;
use function random_bytes;

/**
 * {@see SharedVersionMarkerInterface} on a database row (`routing_kit_version`, one row per marker name), read with one
 * primary-key query per call. Shared by every host that uses the same database; prefer the cache pool adapter when the
 * extra query per request matters.
 *
 * publish() is one conditional write in the bundle's transaction runner: an UPDATE, and an INSERT when the row does not
 * exist yet (a concurrent first insert is caught on the primary key and becomes the UPDATE). A lock conflict surfaces as
 * a TransientStorageFailure. Stateless.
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

    public function publish(string $name): string
    {
        $version = bin2hex(random_bytes(16));
        $table   = $this->schema->versionTable();

        $this->runner->run(function () use ($table, $name, $version): void {
            if ($this->connection->executeStatement('UPDATE ' . $table . ' SET version = ? WHERE name = ?', [$version, $name]) > 0) {
                return;
            }

            try {
                $this->connection->insert($table, ['name' => $name, 'version' => $version]);
            } catch (UniqueConstraintViolationException) {
                // Inserted by a concurrent first publish: this one wins with an UPDATE.
                $this->connection->executeStatement('UPDATE ' . $table . ' SET version = ? WHERE name = ?', [$version, $name]);
            }
        });

        return $version;
    }
}
