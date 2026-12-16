<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Unit\Infrastructure\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Exception;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\PlatformUpsert;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class PlatformUpsertTest extends TestCase
{
    public function testPostgreSqlUsesOnConflict(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->expects(self::once())->method('executeStatement')->with(
            'INSERT INTO t (name, version) VALUES (?, ?) ON CONFLICT (name) DO UPDATE SET version = EXCLUDED.version',
            ['k', 'v'],
        )->willReturn(1);

        PlatformUpsert::execute($connection, 't', ['name' => 'k'], ['version' => 'v']);
    }

    public function testMySqlUsesOnDuplicateKeyUpdate(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQL80Platform());
        $connection->expects(self::once())->method('executeStatement')->with(
            'INSERT INTO t (name, version) VALUES (?, ?) ON DUPLICATE KEY UPDATE version = ?',
            ['k', 'v', 'v'],
        )->willReturn(1);

        PlatformUpsert::execute($connection, 't', ['name' => 'k'], ['version' => 'v']);
    }

    public function testOtherPlatformsUpdateAnExistingRow(): void
    {
        $connection = $this->connection(supportsSavepoints: true);
        $connection->expects(self::once())->method('executeStatement')->with('UPDATE t SET version = ? WHERE name = ?', ['v', 'k'])->willReturn(1);
        $connection->expects(self::never())->method('createSavepoint');

        PlatformUpsert::execute($connection, 't', ['name' => 'k'], ['version' => 'v']);
    }

    public function testOtherPlatformsInsertInsideASavepoint(): void
    {
        $connection = $this->connection(supportsSavepoints: true);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->expects(self::exactly(2))->method('executeStatement')->willReturnOnConsecutiveCalls(0, 1);
        $connection->expects(self::once())->method('createSavepoint');
        $connection->expects(self::once())->method('releaseSavepoint');

        PlatformUpsert::execute($connection, 't', ['name' => 'k'], ['version' => 'v']);
    }

    public function testOtherPlatformsTurnALostInsertRaceIntoTheUpdate(): void
    {
        $connection = $this->connection(supportsSavepoints: true);
        $connection->method('isTransactionActive')->willReturn(true);
        $calls = 0;
        $connection->expects(self::exactly(3))->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$calls): int {
            ++$calls;
            if ($calls === 2) {
                throw new UniqueConstraintViolationException(new class('dup') extends Exception implements DriverException {
                    public function getSQLState(): string
                    {
                        return '23000';
                    }
                }, null);
            }

            return $calls === 3 ? 1 : 0;
        });
        $connection->expects(self::once())->method('rollbackSavepoint');

        PlatformUpsert::execute($connection, 't', ['name' => 'k'], ['version' => 'v']);
    }

    public function testOtherPlatformsWithoutSavepointsStillRecover(): void
    {
        $connection = $this->connection(supportsSavepoints: false);
        $calls      = 0;
        $connection->method('executeStatement')->willReturnCallback(static function () use (&$calls): int {
            ++$calls;
            if ($calls === 2) {
                throw new UniqueConstraintViolationException(new class('dup') extends Exception implements DriverException {
                    public function getSQLState(): string
                    {
                        return '23000';
                    }
                }, null);
            }

            return 0;
        });
        $connection->expects(self::never())->method('createSavepoint');

        PlatformUpsert::execute($connection, 't', ['name' => 'k'], ['version' => 'v']);
        self::assertSame(3, $calls);
    }

    private function connection(bool $supportsSavepoints): Connection&MockObject
    {
        $platform = $this->createStub(AbstractPlatform::class);
        $platform->method('supportsSavepoints')->willReturn($supportsSavepoints);
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);

        return $connection;
    }
}
