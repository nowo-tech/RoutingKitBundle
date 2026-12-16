<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Integration\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\TableExistsException;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Exception;
use Nowo\RoutingKitBundle\Application\Port\SharedVersionMarkerInterface;
use Nowo\RoutingKitBundle\Infrastructure\Console\CopyStorageToDatabaseCommand;
use Nowo\RoutingKitBundle\Infrastructure\Console\CopyStorageToFilesystemCommand;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\DoctrineRoutePathStorage;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\DoctrineUrlRedirectStorage;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\RoutingKitSchema;
use Nowo\RoutingKitBundle\Infrastructure\VersionMarker\DoctrineVersionMarker;
use Nowo\RoutingKitBundle\Model\RoutePathDefinition;
use Nowo\RoutingKitBundle\Model\UrlRedirect;
use Nowo\RoutingKitBundle\Storage\FilesystemRoutePathStorage;
use Nowo\RoutingKitBundle\Storage\FilesystemUrlRedirectStorage;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The one-off copy of the JSON files into the database is idempotent: a second run copies nothing and changes nothing.
 */
#[Group('databases')]
final class CopyStorageToDatabaseCommandTest extends DatabaseTestCase
{
    public function testCopyIsIdempotent(): void
    {
        $paths     = new FilesystemRoutePathStorage($this->baseDir . '/paths.json');
        $redirects = new FilesystemUrlRedirectStorage($this->baseDir . '/redirects.json');
        $about     = $paths->save(new RoutePathDefinition('about', 'en', '/about-us'));
        $paths->save(new RoutePathDefinition('about', 'es', '/sobre-nosotros'));
        $old = $redirects->save((new UrlRedirect())->setSourcePath('/old')->setTargetUrl('/about-us'));
        $redirects->recordHit('/old', new DateTimeImmutable('2026-12-01T08:00:00+00:00'));

        // A row already in the database (same route and locale) is left alone.
        $targetPaths = new DoctrineRoutePathStorage($this->connection);
        $targetPaths->save(new RoutePathDefinition('about', 'es', '/db-wins'));
        $targetRedirects = new DoctrineUrlRedirectStorage($this->connection);
        $marker          = new DoctrineVersionMarker($this->connection);

        $tester = new CommandTester(new CopyStorageToDatabaseCommand($paths, $redirects, $targetPaths, $targetRedirects, new RoutingKitSchema(), $this->connection, $marker));

        self::assertSame(0, $tester->execute(['--create-tables' => true]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('Tables: all present.', $display);
        self::assertStringContainsString('Route paths: 1 copied, 0 overwritten, 1 already in the database.', $display);
        self::assertStringContainsString('URL redirects: 1 copied, 0 overwritten, 0 already in the database.', $display);
        $routeVersion    = $marker->current(SharedVersionMarkerInterface::ROUTE_TABLE);
        $redirectVersion = $marker->current(SharedVersionMarkerInterface::URL_REDIRECTS);
        self::assertNotNull($routeVersion, 'Every worker rebuilds its routes after the copy.');
        self::assertNotNull($redirectVersion);

        $copied = $targetPaths->findById((string) $about->id);
        self::assertSame('/about-us', $copied?->path, 'Rows keep their ids.');
        self::assertSame('/db-wins', $targetPaths->find('about', 'es')?->path);
        $copiedRedirect = $targetRedirects->findById((string) $old->getId());
        self::assertSame(1, $copiedRedirect?->getHits(), 'Hit counts are copied.');
        self::assertEquals(new DateTimeImmutable('2026-12-01T08:00:00+00:00'), $copiedRedirect->getLastHitAt());

        $before = [$targetPaths->all(), $targetRedirects->all()];
        self::assertSame(0, $tester->execute([]));
        $display = $tester->getDisplay();
        self::assertStringContainsString('Route paths: 0 copied, 0 overwritten, 2 already in the database.', $display);
        self::assertStringContainsString('URL redirects: 0 copied, 0 overwritten, 1 already in the database.', $display);
        self::assertStringContainsString('Nothing to copy', $display);
        self::assertEquals($before, [$targetPaths->all(), $targetRedirects->all()], 'A second run changes nothing.');
        self::assertStringContainsString('Version markers published', $display);
        self::assertNotSame($routeVersion, $marker->current(SharedVersionMarkerInterface::ROUTE_TABLE), 'Every run publishes the markers, also when nothing was copied.');
        self::assertNotSame($redirectVersion, $marker->current(SharedVersionMarkerInterface::URL_REDIRECTS));
    }

    public function testCreateTablesCreatesTheMissingOnes(): void
    {
        $schema = new RoutingKitSchema('fresh_');
        $tester = new CommandTester(new CopyStorageToDatabaseCommand(
            new FilesystemRoutePathStorage($this->baseDir . '/none.json'),
            new FilesystemUrlRedirectStorage($this->baseDir . '/none-redirects.json'),
            new DoctrineRoutePathStorage($this->connection, $schema),
            new DoctrineUrlRedirectStorage($this->connection, $schema),
            $schema,
            $this->connection,
            new DoctrineVersionMarker($this->connection, $schema),
        ));

        self::assertSame(0, $tester->execute(['--create-tables' => true]));
        self::assertStringContainsString('Tables created: fresh_routing_kit_path, fresh_routing_kit_redirect, fresh_routing_kit_version.', $tester->getDisplay());
        self::assertSame([], $schema->createMissingTables($this->connection));

        foreach ($schema->tables() as $table) {
            $this->connection->executeStatement('DROP TABLE ' . $table);
        }
    }

    /**
     * ZLJ-I-3: two pods run --create-tables at once; the one that loses finds the table and goes on.
     */
    public function testCreateTablesToleratesATableCreatedMeanwhile(): void
    {
        $real    = $this->connection->createSchemaManager();
        $manager = $this->createStub(AbstractSchemaManager::class);
        $checks  = 0;
        $manager->method('tablesExist')->willReturnCallback(static function () use (&$checks): bool {
            // First look: missing; after the failed CREATE: present (for every table).
            return ++$checks % 2 === 0;
        });
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($this->connection->getDatabasePlatform());
        $connection->method('createSchemaManager')->willReturn($manager);
        $connection->method('executeStatement')->willThrowException(new TableExistsException(new class('exists') extends Exception implements DriverException {
            public function getSQLState(): string
            {
                return '42S01';
            }
        }, null));

        $schema = new RoutingKitSchema();
        self::assertSame([], $schema->createMissingTables($connection), 'Created by the other pod: nothing created here, no error.');
        self::assertTrue($real->tablesExist([RoutingKitSchema::PATH_TABLE]));
    }

    /**
     * ZLJ-L-5: the way back to the JSON files, idempotent.
     */
    public function testCopyToFilesystemIsIdempotent(): void
    {
        $paths     = new DoctrineRoutePathStorage($this->connection);
        $redirects = new DoctrineUrlRedirectStorage($this->connection);
        $paths->save(new RoutePathDefinition('about', 'en', '/about-us'));
        $redirects->save((new UrlRedirect())->setSourcePath('/old')->setTargetUrl('/about-us'));

        $filePaths     = new FilesystemRoutePathStorage($this->baseDir . '/back.json');
        $fileRedirects = new FilesystemUrlRedirectStorage($this->baseDir . '/back-redirects.json');
        $tester        = new CommandTester(new CopyStorageToFilesystemCommand($paths, $redirects, $filePaths, $fileRedirects));

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Route paths: 1 copied, 0 overwritten, 0 already in the files.', $tester->getDisplay());
        self::assertStringContainsString('URL redirects: 1 copied, 0 overwritten, 0 already in the files.', $tester->getDisplay());
        self::assertSame('/about-us', $filePaths->find('about', 'en')?->path);
        self::assertSame('/about-us', $fileRedirects->findBySource('/old')?->getTargetUrl());

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Nothing to copy: the files already hold every row.', $tester->getDisplay());
        self::assertCount(1, $filePaths->all());
    }

    /**
     * ZLJ-v-L-1: a row edited on one side reaches the other only with --overwrite, in both directions.
     */
    public function testOverwriteReplacesEditedRowsInBothDirections(): void
    {
        $filePaths     = new FilesystemRoutePathStorage($this->baseDir . '/edit.json');
        $fileRedirects = new FilesystemUrlRedirectStorage($this->baseDir . '/edit-redirects.json');
        $dbPaths       = new DoctrineRoutePathStorage($this->connection);
        $dbRedirects   = new DoctrineUrlRedirectStorage($this->connection);
        $filePaths->save(new RoutePathDefinition('about', 'en', '/about-us'));
        $fileRedirects->save((new UrlRedirect())->setSourcePath('/old')->setTargetUrl('/about-us'));

        $toDb   = new CommandTester(new CopyStorageToDatabaseCommand($filePaths, $fileRedirects, $dbPaths, $dbRedirects, new RoutingKitSchema(), $this->connection, new DoctrineVersionMarker($this->connection)));
        $toFile = new CommandTester(new CopyStorageToFilesystemCommand($dbPaths, $dbRedirects, $filePaths, $fileRedirects));
        self::assertSame(0, $toDb->execute([]));

        // Edited on the files while the pods still served them: skipped without the flag, copied with it.
        $about = $filePaths->find('about', 'en');
        self::assertInstanceOf(RoutePathDefinition::class, $about);
        $filePaths->save(new RoutePathDefinition('about', 'en', '/about-edited', id: $about->id));
        $old = $fileRedirects->findBySource('/old');
        self::assertInstanceOf(UrlRedirect::class, $old);
        $fileRedirects->save($old->setTargetUrl('/about-edited'));

        self::assertSame(0, $toDb->execute([]));
        self::assertStringContainsString('Route paths: 0 copied, 0 overwritten, 1 already in the database.', $toDb->getDisplay());
        self::assertSame('/about-us', $dbPaths->find('about', 'en')?->path);

        $before = $dbPaths->find('about', 'en')->version;
        self::assertSame(0, $toDb->execute(['--overwrite' => true]));
        self::assertStringContainsString('Route paths: 0 copied, 1 overwritten, 0 already in the database.', $toDb->getDisplay());
        self::assertStringContainsString('URL redirects: 0 copied, 1 overwritten, 0 already in the database.', $toDb->getDisplay());
        self::assertSame('/about-edited', $dbPaths->find('about', 'en')->path);
        self::assertSame('/about-edited', $dbRedirects->findBySource('/old')?->getTargetUrl());
        self::assertSame((int) $before + 1, $dbPaths->find('about', 'en')->version, 'The source wins and the version is bumped.');

        // Edited on the database: the way back loses it without the flag, keeps it with it.
        $row = $dbPaths->find('about', 'en');
        $dbPaths->save(new RoutePathDefinition('about', 'en', '/about-db', id: $row->id, version: $row->version));
        $redirect = $dbRedirects->findBySource('/old');
        $dbRedirects->save($redirect->setTargetUrl('/about-db'));

        self::assertSame(0, $toFile->execute([]));
        self::assertStringContainsString('Nothing to copy: the files already hold every row.', $toFile->getDisplay());
        self::assertSame('/about-edited', $filePaths->find('about', 'en')?->path);

        self::assertSame(0, $toFile->execute(['--overwrite' => true]));
        self::assertStringContainsString('Route paths: 0 copied, 1 overwritten, 0 already in the files.', $toFile->getDisplay());
        self::assertStringContainsString('Copied to the JSON files.', $toFile->getDisplay());
        self::assertSame('/about-db', $filePaths->find('about', 'en')->path);
        self::assertSame('/about-db', $fileRedirects->findBySource('/old')?->getTargetUrl());
        self::assertCount(1, $filePaths->all());
        self::assertCount(1, $fileRedirects->all());
    }
}
