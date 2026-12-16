<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Integration\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Exception;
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

    public function testConcurrentFirstPublishBecomesAnUpdate(): void
    {
        $connection = $this->createMock(Connection::class);
        // UPDATE finds no row, the INSERT loses the race on the primary key, the second UPDATE wins.
        $connection->expects(self::exactly(2))->method('executeStatement')->willReturnOnConsecutiveCalls(0, 1);
        $connection->expects(self::once())->method('insert')
            ->willThrowException(new UniqueConstraintViolationException(new class('dup') extends Exception implements DriverException {
                public function getSQLState(): string
                {
                    return '23000';
                }
            }, null));
        $runner = new class implements TransactionRunnerInterface {
            public function run(callable $operation): mixed
            {
                return $operation();
            }
        };

        $version = (new DoctrineVersionMarker($connection, runner: $runner))->publish(SharedVersionMarkerInterface::ROUTE_TABLE);

        self::assertSame(32, strlen($version));
    }
}
