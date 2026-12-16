<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Integration\Doctrine;

use DateTimeImmutable;
use Nowo\RoutingKitBundle\Application\Port\SharedVersionMarkerInterface;
use Nowo\RoutingKitBundle\Infrastructure\Console\CopyStorageToDatabaseCommand;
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
        self::assertStringContainsString('Route paths: 1 copied, 1 already in the database.', $display);
        self::assertStringContainsString('URL redirects: 1 copied, 0 already in the database.', $display);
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
        self::assertStringContainsString('Route paths: 0 copied, 2 already in the database.', $display);
        self::assertStringContainsString('URL redirects: 0 copied, 1 already in the database.', $display);
        self::assertStringContainsString('Nothing to copy', $display);
        self::assertEquals($before, [$targetPaths->all(), $targetRedirects->all()], 'A second run changes nothing.');
        self::assertSame($routeVersion, $marker->current(SharedVersionMarkerInterface::ROUTE_TABLE), 'Nothing copied: the markers do not move.');
        self::assertSame($redirectVersion, $marker->current(SharedVersionMarkerInterface::URL_REDIRECTS));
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
}
