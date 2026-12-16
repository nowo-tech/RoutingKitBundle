<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Integration\Doctrine;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Nowo\RoutingKitBundle\Application\Port\SharedVersionMarkerInterface;
use Nowo\RoutingKitBundle\Infrastructure\VersionMarker\DoctrineVersionMarker;
use Nowo\RoutingKitBundle\Tests\Support\TestDatabase;
use Nowo\TransactionContract\TransactionRunnerInterface;
use PHPUnit\Framework\Attributes\Group;

use function strlen;

#[Group('databases')]
final class DoctrineVersionMarkerTest extends DatabaseTestCase
{
    public function testTwoConnectionsShareTheMarker(): void
    {
        $hostA = new DoctrineVersionMarker($this->connection);
        $other = TestDatabase::connect(TestDatabase::params($this->baseDir . '/routing.sqlite'));
        $hostB = new DoctrineVersionMarker($other);

        self::assertNull($hostB->current(SharedVersionMarkerInterface::ROUTE_TABLE));
        $first = $hostA->publish(SharedVersionMarkerInterface::ROUTE_TABLE);
        self::assertSame($first, $hostB->current(SharedVersionMarkerInterface::ROUTE_TABLE));

        $second = $hostB->publish(SharedVersionMarkerInterface::ROUTE_TABLE);
        self::assertNotSame($first, $second);
        self::assertSame($second, $hostA->current(SharedVersionMarkerInterface::ROUTE_TABLE));
        self::assertNull($hostA->current(SharedVersionMarkerInterface::URL_REDIRECTS));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM routing_kit_version'));
        $other->close();
    }

    /**
     * ZLJ-I-1: host B inserted the first row while host A's transaction was open. A's first publish meets the key and
     * must leave its transaction usable (PostgreSQL aborts a transaction on a failed INSERT: 25P02).
     */
    public function testFirstPublishInsideAnOpenTransactionMeetsAnotherHostsRow(): void
    {
        $other = TestDatabase::connect(TestDatabase::params($this->baseDir . '/routing.sqlite'));
        $hostA = new DoctrineVersionMarker($this->connection);

        $this->connection->beginTransaction();
        self::assertNull($hostA->current(SharedVersionMarkerInterface::ROUTE_TABLE));
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            // SQLite has one writer: host B's row is there before A writes.
            $this->connection->rollBack();
            (new DoctrineVersionMarker($other))->publish(SharedVersionMarkerInterface::ROUTE_TABLE);
            $this->connection->beginTransaction();
        } else {
            (new DoctrineVersionMarker($other))->publish(SharedVersionMarkerInterface::ROUTE_TABLE);
        }

        $mine = $hostA->publish(SharedVersionMarkerInterface::ROUTE_TABLE);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM routing_kit_version'), 'The transaction is still usable.');
        $this->connection->commit();

        self::assertSame($mine, (new DoctrineVersionMarker($other))->current(SharedVersionMarkerInterface::ROUTE_TABLE));
        self::assertSame(
            [SharedVersionMarkerInterface::ROUTE_TABLE => $mine, SharedVersionMarkerInterface::URL_REDIRECTS => null],
            $hostA->currentAll([SharedVersionMarkerInterface::ROUTE_TABLE, SharedVersionMarkerInterface::URL_REDIRECTS]),
        );
        $other->close();
    }

    public function testPublishRunsInTheTransactionRunner(): void
    {
        $runner = new class implements TransactionRunnerInterface {
            public int $runs = 0;

            public function run(callable $operation): mixed
            {
                ++$this->runs;

                return $operation();
            }
        };

        $version = (new DoctrineVersionMarker($this->connection, runner: $runner))->publish(SharedVersionMarkerInterface::URL_REDIRECTS);

        self::assertSame(32, strlen($version));
        self::assertSame(1, $runner->runs);
    }
}
