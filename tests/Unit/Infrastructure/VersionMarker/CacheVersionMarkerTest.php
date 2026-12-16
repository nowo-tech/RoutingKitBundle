<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Unit\Infrastructure\VersionMarker;

use Nowo\RoutingKitBundle\Application\Port\SharedVersionMarkerInterface;
use Nowo\RoutingKitBundle\Infrastructure\VersionMarker\CacheVersionMarker;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class CacheVersionMarkerTest extends TestCase
{
    public function testTwoHostsSharingThePoolSeeEachOthersVersion(): void
    {
        $pool  = new ArrayAdapter();
        $hostA = new CacheVersionMarker($pool);
        $hostB = new CacheVersionMarker($pool);
        self::assertNull($hostB->current(SharedVersionMarkerInterface::ROUTE_TABLE));

        $version = $hostA->publish(SharedVersionMarkerInterface::ROUTE_TABLE);

        self::assertSame($version, $hostB->current(SharedVersionMarkerInterface::ROUTE_TABLE));
        self::assertNull($hostB->current(SharedVersionMarkerInterface::URL_REDIRECTS));
        self::assertTrue($pool->hasItem(CacheVersionMarker::KEY_PREFIX . 'route_table'));
        self::assertSame(
            [SharedVersionMarkerInterface::ROUTE_TABLE => $version, SharedVersionMarkerInterface::URL_REDIRECTS => null],
            $hostB->currentAll([SharedVersionMarkerInterface::ROUTE_TABLE, SharedVersionMarkerInterface::URL_REDIRECTS]),
        );
    }

    public function testPoolRefusingTheWriteFails(): void
    {
        $item = $this->createMock(CacheItemInterface::class);
        $item->method('set')->willReturnSelf();
        $item->method('expiresAfter')->willReturnSelf();
        $pool = $this->createMock(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);
        $pool->method('save')->willReturn(false);

        $this->expectException(RuntimeException::class);
        (new CacheVersionMarker($pool))->publish('route_table');
    }

    public function testRejectsAnInvalidName(): void
    {
        $this->expectException(RuntimeException::class);
        (new CacheVersionMarker(new ArrayAdapter()))->current('Route Table');
    }
}
