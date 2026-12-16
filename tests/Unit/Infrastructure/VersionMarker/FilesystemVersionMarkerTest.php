<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Unit\Infrastructure\VersionMarker;

use Nowo\RoutingKitBundle\Application\Port\SharedVersionMarkerInterface;
use Nowo\RoutingKitBundle\Infrastructure\VersionMarker\FilesystemVersionMarker;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

use function file_put_contents;
use function mkdir;
use function sys_get_temp_dir;
use function uniqid;

final class FilesystemVersionMarkerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rk_marker_' . uniqid('', true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testPublishesOneFilePerMarker(): void
    {
        $marker = new FilesystemVersionMarker($this->dir . '/nested');
        self::assertNull($marker->current(SharedVersionMarkerInterface::ROUTE_TABLE));

        $routes    = $marker->publish(SharedVersionMarkerInterface::ROUTE_TABLE);
        $redirects = $marker->publish(SharedVersionMarkerInterface::URL_REDIRECTS);

        self::assertSame($routes, $marker->current(SharedVersionMarkerInterface::ROUTE_TABLE));
        self::assertSame($redirects, $marker->current(SharedVersionMarkerInterface::URL_REDIRECTS));
        self::assertSame(
            [SharedVersionMarkerInterface::ROUTE_TABLE => $routes, SharedVersionMarkerInterface::URL_REDIRECTS => $redirects],
            $marker->currentAll([SharedVersionMarkerInterface::ROUTE_TABLE, SharedVersionMarkerInterface::URL_REDIRECTS]),
        );
        self::assertNotSame($routes, $marker->publish(SharedVersionMarkerInterface::ROUTE_TABLE));
        self::assertSame($this->dir . '/nested/nowo_routing_kit_route_table.version', $marker->file(SharedVersionMarkerInterface::ROUTE_TABLE));
    }

    public function testBlankFileReadsAsNoVersion(): void
    {
        $marker = new FilesystemVersionMarker($this->dir);
        mkdir($this->dir, 0777, true);
        file_put_contents($marker->file('route_table'), " \n");

        self::assertNull($marker->current('route_table'));
    }

    public function testUnwritableDirectoryFails(): void
    {
        mkdir($this->dir, 0777, true);
        file_put_contents($this->dir . '/file', 'x');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to create the version marker directory');
        (new FilesystemVersionMarker($this->dir . '/file'))->publish('route_table');
    }

    public function testMarkerFileThatCannotBeReplacedFails(): void
    {
        $marker = new FilesystemVersionMarker($this->dir);
        mkdir($marker->file('route_table'), 0777, true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to write the version marker');
        $marker->publish('route_table');
    }

    public function testRejectsAnInvalidName(): void
    {
        $this->expectException(RuntimeException::class);
        (new FilesystemVersionMarker($this->dir))->current('../etc');
    }
}
