<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Integration\Doctrine;

use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Exception;
use Nowo\RoutingKitBundle\Concurrency\StorageWriteLedger;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\DoctrineRoutePathStorage;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\RoutingKitSchema;
use Nowo\RoutingKitBundle\Model\AliasMode;
use Nowo\RoutingKitBundle\Model\CanonicalStyle;
use Nowo\RoutingKitBundle\Model\RoutePathDefinition;
use Nowo\RoutingKitBundle\Model\TrailingSlashStyle;
use Nowo\RoutingKitBundle\Storage\StaleVersionException;
use Nowo\RoutingKitBundle\Tests\Support\TestDatabase;
use Nowo\TransactionContract\TransactionRunnerInterface;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

#[Group('databases')]
final class DoctrineRoutePathStorageTest extends DatabaseTestCase
{
    public function testCrudKeepsEveryField(): void
    {
        $ledger  = new StorageWriteLedger();
        $storage = new DoctrineRoutePathStorage($this->connection, new RoutingKitSchema(), $ledger);

        $saved = $storage->save(new RoutePathDefinition('about', 'en', '/about-us', CanonicalStyle::WithPrefix, TrailingSlashStyle::Keep, AliasMode::Alias, false, 'App\\Controller\\AboutController::index'));
        self::assertNotNull($saved->id);
        self::assertSame(1, $saved->version);
        $storage->save(new RoutePathDefinition('about', 'es', '/sobre-nosotros'));
        $storage->save(new RoutePathDefinition('contact', 'en', '/contact'));

        $found = $storage->findById($saved->id);
        self::assertInstanceOf(RoutePathDefinition::class, $found);
        self::assertSame('/about-us', $found->path);
        self::assertSame(CanonicalStyle::WithPrefix, $found->canonicalStyle);
        self::assertSame(TrailingSlashStyle::Keep, $found->trailingSlash);
        self::assertSame(AliasMode::Alias, $found->aliasMode);
        self::assertFalse($found->enabled);
        self::assertSame('App\\Controller\\AboutController::index', $found->controller);
        self::assertSame(1, $found->version);

        self::assertCount(3, $storage->all());
        self::assertCount(2, $storage->findByRouteName('about'));
        self::assertSame([], $storage->findByRouteName('ABOUT'), 'Route names compare exactly.');
        self::assertSame('/sobre-nosotros', $storage->find('about', 'es')?->path);
        self::assertNull($storage->find('about', 'fr'));
        self::assertNull($storage->findById('missing'));

        $updated = $storage->save($found->withVersion(1));
        self::assertSame(2, $updated->version);
        $blind = $storage->save(new RoutePathDefinition('about', 'en', '/about', id: $saved->id));
        self::assertSame(3, $blind->version, 'A save without a version is not checked but still bumps it.');

        $storage->delete($saved->id);
        $storage->delete('missing');
        self::assertNull($storage->findById($saved->id));
        self::assertSame(6, $ledger->count(), 'Every write that changed a row counts for CONFLICT_002 detection.');
    }

    public function testStaleVersionIsRefusedAndNothingChanges(): void
    {
        $storage = new DoctrineRoutePathStorage($this->connection);
        $row     = $storage->save(new RoutePathDefinition('about', 'en', '/about'));

        // Two editors read version 1; the first one saves.
        $storage->save($row->withVersion(1));

        try {
            $storage->save(new RoutePathDefinition('about', 'en', '/stale', id: $row->id, version: 1));
            self::fail('A stale version must be refused.');
        } catch (StaleVersionException $stale) {
            self::assertSame($row->id, $stale->rowId);
            self::assertSame(1, $stale->expectedVersion);
            self::assertSame(2, $stale->storedVersion);
        }
        self::assertSame('/about', $storage->findById((string) $row->id)?->path);

        // Edit of a row another request deleted.
        $storage->delete((string) $row->id);
        $this->expectException(StaleVersionException::class);
        $storage->save($row->withVersion(2));
    }

    public function testDuplicateRouteAndLocaleIsRefused(): void
    {
        $storage = new DoctrineRoutePathStorage($this->connection);
        $storage->save(new RoutePathDefinition('about', 'en', '/about'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A path already exists for route "about" and locale "en".');
        $storage->save(new RoutePathDefinition('about', 'en', '/other'));
    }

    public function testUniqueViolationOfARaceIsADuplicate(): void
    {
        $runner = new class implements TransactionRunnerInterface {
            public function run(callable $operation): mixed
            {
                throw new UniqueConstraintViolationException(new class('dup') extends Exception implements DriverException {
                    public function getSQLState(): string
                    {
                        return '23000';
                    }
                }, null);
            }
        };

        $this->expectExceptionMessage('A path already exists for route "about" and locale "en".');
        (new DoctrineRoutePathStorage($this->connection, runner: $runner))->save(new RoutePathDefinition('about', 'en', '/about'));
    }

    public function testReplaceAllIsAtomic(): void
    {
        $storage = new DoctrineRoutePathStorage($this->connection);
        $storage->save(new RoutePathDefinition('old', 'en', '/old'));

        $rows = $storage->replaceAll([
            new RoutePathDefinition('about', 'en', '/about', id: 'rk_keep'),
            new RoutePathDefinition('about', 'es', '/sobre', version: 7),
        ]);
        self::assertCount(2, $rows);
        self::assertSame([1, 1], [$rows[0]->version, $rows[1]->version]);
        self::assertNull($storage->find('old', 'en'));
        self::assertSame('/about', $storage->findById('rk_keep')?->path);

        try {
            $storage->replaceAll([new RoutePathDefinition('x', 'en', '/x'), new RoutePathDefinition('x', 'en', '/y')]);
            self::fail('Duplicate rows must be refused.');
        } catch (RuntimeException) {
        }
        self::assertCount(2, $storage->all(), 'A refused replace leaves the table as it was.');
    }

    public function testSecondConnectionSeesTheWrites(): void
    {
        $other = TestDatabase::connect(TestDatabase::params($this->baseDir . '/routing.sqlite'));
        (new DoctrineRoutePathStorage($this->connection))->save(new RoutePathDefinition('about', 'en', '/about'));

        self::assertSame('/about', (new DoctrineRoutePathStorage($other))->find('about', 'en')?->path);
        $other->close();
    }
}
