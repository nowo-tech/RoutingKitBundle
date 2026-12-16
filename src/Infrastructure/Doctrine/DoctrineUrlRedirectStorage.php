<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Infrastructure\Doctrine;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Nowo\RoutingKitBundle\Concurrency\StorageWriteLedger;
use Nowo\RoutingKitBundle\Model\UrlRedirect;
use Nowo\RoutingKitBundle\Storage\StaleVersionException;
use Nowo\RoutingKitBundle\Storage\UrlRedirectStorageInterface;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

use function bin2hex;
use function in_array;
use function is_numeric;
use function is_scalar;
use function is_string;
use function random_bytes;
use function sprintf;

/**
 * Doctrine DBAL {@see UrlRedirectStorageInterface} (since 1.21.0, `storage.backend: doctrine`): operator URL redirects
 * in the database, shared by every host and pod.
 *
 * Never touches the host's entity manager. Writes run in one transaction of the bundle's runner (lock conflicts become a
 * TransientStorageFailure, 409 CONFLICT_001 on the admin routes). Concurrency control (REQ-RUNTIME-003 rule 4): a unique
 * source path, an optimistic `version` checked by a conditional UPDATE ({@see StaleVersionException}), and an atomic
 * `hits = hits + 1` counter that does not move the version (an insert keeps the model's hit count: the copy command). Source paths are re-checked in PHP (`===`). Stateless.
 */
final readonly class DoctrineUrlRedirectStorage implements UrlRedirectStorageInterface
{
    /** Column types the drivers cannot infer from the PHP value (PostgreSQL rejects an integer for a boolean). */
    private const TYPES = ['enabled' => Types::BOOLEAN];

    private TransactionRunnerInterface $runner;

    public function __construct(
        private Connection $connection,
        private RoutingKitSchema $schema = new RoutingKitSchema(),
        private ?StorageWriteLedger $writeLedger = null,
        ?TransactionRunnerInterface $runner = null,
        private ?LoggerInterface $logger = null,
    ) {
        $this->runner = $runner ?? DoctrineTransactionRunner::forConnection($connection);
    }

    public function all(): array
    {
        $out = [];
        foreach ($this->connection->fetchAllAssociative('SELECT * FROM ' . $this->schema->redirectTable() . ' ORDER BY source_path, id') as $row) {
            $out[] = $this->hydrate($row);
        }

        return $out;
    }

    public function findById(string $id): ?UrlRedirect
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM ' . $this->schema->redirectTable() . ' WHERE id = ?', [$id]);
        if ($row === false) {
            return null;
        }
        $redirect = $this->hydrate($row);

        return $redirect->getId() === $id ? $redirect : null;
    }

    public function findBySource(string $sourcePath): ?UrlRedirect
    {
        foreach ($this->connection->fetchAllAssociative('SELECT * FROM ' . $this->schema->redirectTable() . ' WHERE source_path = ?', [$sourcePath]) as $row) {
            $redirect = $this->hydrate($row);
            if ($redirect->getSourcePath() === $sourcePath) {
                return $redirect;
            }
        }

        return null;
    }

    /**
     * Same rules as the JSON storage: the source path normalised as {@see UrlRedirect::normalizePath()} does, the
     * status one of {@see UrlRedirect::STATUS_CODES}. A row that breaks them (written by hand or by another tool) is
     * skipped with a warning, never served.
     */
    public function enabledMap(): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT id, source_path, target_url, status_code, enabled FROM ' . $this->schema->redirectTable() . ' ORDER BY source_path');

        $map = [];
        foreach ($rows as $row) {
            if (!(bool) ($row['enabled'] ?? false)) {
                continue;
            }

            $source = is_string($row['source_path'] ?? null) ? UrlRedirect::normalizePath($row['source_path']) : '';
            $target = $row['target_url'] ?? null;
            $status = is_numeric($row['status_code'] ?? null) ? (int) $row['status_code'] : 0;
            if ($source === '' || !is_string($target) || $target === '' || !in_array($status, UrlRedirect::STATUS_CODES, true)) {
                $this->logger?->warning('RoutingKit: redirect row "{id}" skipped (invalid source path, target or status code).', ['id' => is_scalar($row['id'] ?? null) ? (string) $row['id'] : '?']);

                continue;
            }

            $map[$source] = ['target' => $target, 'status' => $status];
        }

        return $map;
    }

    public function save(UrlRedirect $redirect): UrlRedirect
    {
        $id = $redirect->getId();
        if ($id === null || $id === '') {
            $id = 'rd_' . bin2hex(random_bytes(8));
        }

        try {
            $version = $this->runner->run(function () use ($redirect, $id): int {
                $taken = $this->findBySource($redirect->getSourcePath());
                if ($taken instanceof UrlRedirect && $taken->getId() !== $id) {
                    throw $this->duplicate($redirect);
                }

                $table    = $this->schema->redirectTable();
                $values   = $this->columns($redirect);
                $expected = $redirect->getVersion();
                if ($expected !== null) {
                    if ($this->connection->update($table, $values + ['version' => $expected + 1], ['id' => $id, 'version' => $expected], self::TYPES) === 0) {
                        throw new StaleVersionException($id, $expected, $this->storedVersion($id));
                    }

                    return $expected + 1;
                }

                $stored = $this->storedVersion($id);
                if ($stored === null) {
                    $this->connection->insert($table, ['id' => $id] + $values + ['hits' => $redirect->getHits(), 'last_hit_at' => $this->date($redirect->getLastHitAt()), 'version' => 1], self::TYPES);

                    return 1;
                }

                $this->connection->update($table, $values + ['version' => $stored + 1], ['id' => $id], self::TYPES);

                return $stored + 1;
            });
        } catch (Throwable $failure) {
            // A concurrent save took the same source path between the check and the write.
            throw $failure instanceof UniqueConstraintViolationException ? $this->duplicate($redirect) : $failure;
        }

        $this->writeLedger?->record();

        return $redirect->setId($id)->setVersion($version);
    }

    public function delete(string $id): void
    {
        $deleted = $this->runner->run(fn (): int => (int) $this->connection->delete($this->schema->redirectTable(), ['id' => $id]));
        if ($deleted > 0) {
            $this->writeLedger?->record();
        }
    }

    public function recordHit(string $sourcePath, DateTimeImmutable $at): void
    {
        // One atomic statement (REQ-RUNTIME-003 rule 4: counters never read-modify-write); the version does not move.
        $this->connection->executeStatement(
            'UPDATE ' . $this->schema->redirectTable() . ' SET hits = hits + 1, last_hit_at = ? WHERE source_path = ?',
            [$this->date($at), $sourcePath],
        );
    }

    private function storedVersion(string $id): ?int
    {
        $version = $this->connection->fetchOne('SELECT version FROM ' . $this->schema->redirectTable() . ' WHERE id = ?', [$id]);

        return is_numeric($version) ? (int) $version : null;
    }

    /**
     * Editable columns (never hits / last_hit_at: the counter is only moved by recordHit()).
     *
     * @return array<string, mixed>
     */
    private function columns(UrlRedirect $redirect): array
    {
        return [
            'source_path' => $redirect->getSourcePath(),
            'target_url'  => $redirect->getTargetUrl(),
            'status_code' => $redirect->getStatusCode(),
            'enabled'     => $redirect->isEnabled(),
            'note'        => $redirect->getNote(),
            'created_at'  => $this->date($redirect->getCreatedAt()),
            'updated_at'  => $this->date($redirect->getUpdatedAt()),
            'created_by'  => $redirect->getCreatedBy(),
            'updated_by'  => $redirect->getUpdatedBy(),
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): UrlRedirect
    {
        $row['enabled'] = (bool) ($row['enabled'] ?? true);
        $row['hits']    = is_numeric($row['hits'] ?? null) ? (int) $row['hits'] : 0;

        return UrlRedirect::fromArray($row);
    }

    private function date(?DateTimeImmutable $date): ?string
    {
        return $date?->format(DateTimeInterface::ATOM);
    }

    private function duplicate(UrlRedirect $redirect): RuntimeException
    {
        return new RuntimeException(sprintf('A redirect already exists for "%s".', $redirect->getSourcePath()));
    }
}
