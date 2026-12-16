<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Infrastructure\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Nowo\RoutingKitBundle\Concurrency\StorageWriteLedger;
use Nowo\RoutingKitBundle\Model\RoutePathDefinition;
use Nowo\RoutingKitBundle\Storage\RoutePathStorageInterface;
use Nowo\RoutingKitBundle\Storage\StaleVersionException;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use RuntimeException;
use Throwable;

use function array_values;
use function is_numeric;
use function sprintf;
use function uniqid;

/**
 * Doctrine DBAL {@see RoutePathStorageInterface} (since 1.21.0, `storage.backend: doctrine`): the route path table in
 * the database, shared by every host and pod.
 *
 * Never touches the host's entity manager: plain DBAL statements on the configured connection, every write in one
 * transaction of the bundle's runner (transaction-doctrine; lock conflicts become a TransientStorageFailure, 409
 * CONFLICT_001 on the admin routes). Concurrency control (REQ-RUNTIME-003 rule 4): a unique (route_name, locale) key,
 * and an optimistic `version` checked by a conditional UPDATE when the definition carries one
 * ({@see StaleVersionException}). Keys are re-checked in PHP (`===`). Stateless.
 */
final readonly class DoctrineRoutePathStorage implements RoutePathStorageInterface
{
    /** Column types the drivers cannot infer from the PHP value (PostgreSQL rejects an integer for a boolean). */
    private const TYPES = ['enabled' => Types::BOOLEAN];

    private TransactionRunnerInterface $runner;

    public function __construct(
        private Connection $connection,
        private RoutingKitSchema $schema = new RoutingKitSchema(),
        private ?StorageWriteLedger $writeLedger = null,
        ?TransactionRunnerInterface $runner = null,
    ) {
        $this->runner = $runner ?? DoctrineTransactionRunner::forConnection($connection);
    }

    public function all(): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT * FROM ' . $this->schema->pathTable() . ' ORDER BY route_name, locale, id');

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrate($row);
        }

        return $out;
    }

    public function find(string $routeName, string $locale): ?RoutePathDefinition
    {
        $rows = $this->connection->fetchAllAssociative('SELECT * FROM ' . $this->schema->pathTable() . ' WHERE route_name = ? AND locale = ?', [$routeName, $locale]);
        foreach ($rows as $row) {
            $definition = $this->hydrate($row);
            if ($definition->routeName === $routeName && $definition->locale === $locale) {
                return $definition;
            }
        }

        return null;
    }

    public function findById(string $id): ?RoutePathDefinition
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM ' . $this->schema->pathTable() . ' WHERE id = ?', [$id]);
        if ($row === false) {
            return null;
        }
        $definition = $this->hydrate($row);

        return $definition->id === $id ? $definition : null;
    }

    public function findByRouteName(string $routeName): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT * FROM ' . $this->schema->pathTable() . ' WHERE route_name = ? ORDER BY locale, id', [$routeName]);

        $out = [];
        foreach ($rows as $row) {
            $definition = $this->hydrate($row);
            if ($definition->routeName === $routeName) {
                $out[] = $definition;
            }
        }

        return $out;
    }

    public function save(RoutePathDefinition $definition): RoutePathDefinition
    {
        $id = $definition->id ?? uniqid('rk_', true);

        try {
            $saved = $this->runner->run(function () use ($definition, $id): RoutePathDefinition {
                $taken = $this->find($definition->routeName, $definition->locale);
                if ($taken instanceof RoutePathDefinition && $taken->id !== $id) {
                    throw $this->duplicate($definition);
                }

                $table  = $this->schema->pathTable();
                $values = $this->columns($definition);
                if ($definition->version !== null) {
                    $updated = $this->connection->update($table, $values + ['version' => $definition->version + 1], ['id' => $id, 'version' => $definition->version], self::TYPES);
                    if ($updated === 0) {
                        throw new StaleVersionException($id, $definition->version, $this->storedVersion($id));
                    }

                    return $definition->withId($id)->withVersion($definition->version + 1);
                }

                $stored = $this->storedVersion($id);
                if ($stored === null) {
                    $this->connection->insert($table, ['id' => $id] + $values + ['version' => 1], self::TYPES);

                    return $definition->withId($id)->withVersion(1);
                }

                $this->connection->update($table, $values + ['version' => $stored + 1], ['id' => $id], self::TYPES);

                return $definition->withId($id)->withVersion($stored + 1);
            });
        } catch (Throwable $failure) {
            // A concurrent save took the same (route, locale) between the check and the write.
            throw $failure instanceof UniqueConstraintViolationException ? $this->duplicate($definition) : $failure;
        }

        $this->writeLedger?->record();

        return $saved;
    }

    public function delete(string $id): void
    {
        $deleted = $this->runner->run(fn (): int => (int) $this->connection->delete($this->schema->pathTable(), ['id' => $id]));
        if ($deleted > 0) {
            $this->writeLedger?->record();
        }
    }

    public function replaceAll(array $definitions): array
    {
        $prepared = [];
        $seen     = [];
        foreach ($definitions as $definition) {
            $key = $definition->routeName . "\0" . $definition->locale;
            if (isset($seen[$key])) {
                throw $this->duplicate($definition);
            }
            $seen[$key]    = true;
            $id            = $definition->id ?? uniqid('rk_', true);
            $prepared[$id] = $definition->withId($id)->withVersion(1);
        }

        $this->runner->run(function () use ($prepared): void {
            $table = $this->schema->pathTable();
            $this->connection->executeStatement('DELETE FROM ' . $table);
            foreach ($prepared as $id => $definition) {
                $this->connection->insert($table, ['id' => $id] + $this->columns($definition) + ['version' => 1], self::TYPES);
            }
        });
        $this->writeLedger?->record();

        return array_values($prepared);
    }

    private function storedVersion(string $id): ?int
    {
        $version = $this->connection->fetchOne('SELECT version FROM ' . $this->schema->pathTable() . ' WHERE id = ?', [$id]);

        return is_numeric($version) ? (int) $version : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function columns(RoutePathDefinition $definition): array
    {
        return [
            'route_name'      => $definition->routeName,
            'locale'          => $definition->locale,
            'path'            => $definition->path,
            'canonical_style' => $definition->canonicalStyle->value,
            'trailing_slash'  => $definition->trailingSlash->value,
            'alias_mode'      => $definition->aliasMode->value,
            'enabled'         => $definition->enabled,
            'controller'      => $definition->controller,
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): RoutePathDefinition
    {
        $row['enabled'] = (bool) ($row['enabled'] ?? true);

        return RoutePathDefinition::fromArray($row);
    }

    private function duplicate(RoutePathDefinition $definition): RuntimeException
    {
        return new RuntimeException(sprintf('A path already exists for route "%s" and locale "%s".', $definition->routeName, $definition->locale));
    }
}
