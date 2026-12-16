<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Unit\Routing;

use Nowo\RoutingKitBundle\Application\Port\SharedVersionMarkerInterface;
use Nowo\RoutingKitBundle\Routing\RouteCacheInvalidator;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpKernel\CacheWarmer\WarmableInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Service\ResetInterface;

use const LOCK_EX;
use const LOCK_UN;

final class RouteCacheInvalidatorTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/rk_cache_' . uniqid('', true);
        mkdir($this->cacheDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->cacheDir);
    }

    public function testInvalidateRemovesFilesAndWarmsRouter(): void
    {
        file_put_contents($this->cacheDir . '/url_generating_routes.php', 'x');
        file_put_contents($this->cacheDir . '/url_matching_routes.php.meta', 'x');

        mkdir($this->cacheDir . '/url_matching/nested', 0777, true);
        file_put_contents($this->cacheDir . '/url_matching/nested/file.php', 'x');

        mkdir($this->cacheDir . '/url_generating', 0777, true);
        file_put_contents($this->cacheDir . '/url_generating/file.php', 'x');

        $router = new WarmableRouterForInvalidator();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('info')
            ->with('RoutingKit: router cache invalidated.');

        $invalidator = new RouteCacheInvalidator($router, $this->cacheDir, $logger);
        $invalidator->invalidate();

        self::assertFileDoesNotExist($this->cacheDir . '/url_generating_routes.php');
        self::assertFileDoesNotExist($this->cacheDir . '/url_matching_routes.php.meta');
        self::assertDirectoryDoesNotExist($this->cacheDir . '/url_matching');
        self::assertDirectoryDoesNotExist($this->cacheDir . '/url_generating');
        self::assertSame([$this->cacheDir], $router->warmUps);
    }

    public function testInvalidateSkipsWarmUpForNonWarmableRouter(): void
    {
        $router = $this->createMock(RouterInterface::class);
        $router->method('getContext')->willReturn(new RequestContext());
        $router->method('getRouteCollection')->willReturn(new RouteCollection());
        $router->method('generate')->willReturn('/generated');
        $router->method('match')->willReturn([]);

        $invalidator = new RouteCacheInvalidator($router, $this->cacheDir);
        $invalidator->invalidate();

        self::assertDirectoryExists($this->cacheDir);
    }

    public function testRefreshResetsResettableRouterAndLoaderOnlyWhenVersionChanges(): void
    {
        $router   = new ResettableRouterForInvalidator();
        $logger   = $this->createMock(LoggerInterface::class);
        $messages = [];
        $logger->method('info')->willReturnCallback(static function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        $invalidator = new RouteCacheInvalidator($router, $this->cacheDir, $logger);

        self::assertFalse($invalidator->refreshIfStale(), 'First request only records the version.');
        self::assertFalse($invalidator->refreshIfStale());

        file_put_contents($invalidator->getVersionFile(), "  \n");
        self::assertFalse($invalidator->refreshIfStale(), 'A blank version file equals a missing one.');

        file_put_contents($invalidator->getVersionFile(), "v2\n");
        self::assertTrue($invalidator->refreshIfStale());
        self::assertFalse($invalidator->refreshIfStale());
        self::assertSame(2, $router->resets, 'Once to rebuild the compiled routes of this cache directory, once for the worker.');
        self::assertSame([
            'RoutingKit: compiled routes rebuilt for route table version {version}.',
            'RoutingKit: route table changed in another worker, router state reset.',
        ], $messages);
        self::assertSame('v2', file_get_contents($this->cacheDir . '/' . RouteCacheInvalidator::APPLIED_FILE));
    }

    public function testInvalidateWritesNewVersionEachTime(): void
    {
        $invalidator = new RouteCacheInvalidator(new ResettableRouterForInvalidator(), $this->cacheDir);

        $invalidator->invalidate();
        $first = file_get_contents($invalidator->getVersionFile());
        $invalidator->invalidate();

        self::assertNotSame($first, file_get_contents($invalidator->getVersionFile()));
        self::assertSame($this->cacheDir . '/' . RouteCacheInvalidator::VERSION_FILE, $invalidator->getVersionFile());
        self::assertFalse($invalidator->refreshIfStale(), 'The invalidating worker is already up to date.');
    }

    public function testWarnsWhenRouterCannotBeRebuiltInProcess(): void
    {
        $router = $this->createMock(RouterInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            'RoutingKit: router "{class}" cannot be rebuilt in-process; restart workers to apply path changes.',
            self::callback(static fn (array $context): bool => isset($context['class'])),
        );

        (new RouteCacheInvalidator($router, $this->cacheDir, $logger))->invalidate();
    }

    public function testWarnsWhenVersionCannotBePublished(): void
    {
        // The "cache directory" is a file: neither the marker nor the lock can be written.
        $blocked = $this->cacheDir . '/blocked';
        @mkdir($this->cacheDir, 0777, true);
        file_put_contents($blocked, 'x');
        $logger   = $this->createMock(LoggerInterface::class);
        $warnings = [];
        $logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
            $warnings[] = $message;
        });

        $invalidator = new RouteCacheInvalidator(new ResettableRouterForInvalidator(), $blocked, $logger);
        $invalidator->invalidate();

        self::assertContains('RoutingKit: unable to publish the route table version ({error}), other workers keep their routes until restarted.', $warnings);
        self::assertNull($invalidator->currentVersion());
    }

    public function testFirstRequestRebuildsCompiledRoutesBuiltFromAnotherVersion(): void
    {
        $marker                                                      = new InMemoryVersionMarker();
        $marker->versions[SharedVersionMarkerInterface::ROUTE_TABLE] = 'v-db';
        $router                                                      = new ResettableRouterForInvalidator();
        @mkdir($this->cacheDir, 0777, true);
        file_put_contents($this->cacheDir . '/url_matching_routes.php', '<?php return [];');

        $invalidator = new RouteCacheInvalidator($router, $this->cacheDir, null, null, $marker);

        self::assertTrue($invalidator->refreshIfStale(), 'A pod started from a warmed image rebuilds its compiled routes.');
        self::assertFileDoesNotExist($this->cacheDir . '/url_matching_routes.php');
        self::assertSame('v-db', file_get_contents($this->cacheDir . '/' . RouteCacheInvalidator::APPLIED_FILE));
        self::assertFalse($invalidator->refreshIfStale());

        // A second worker of the same pod finds the compiled routes current: no rebuild, nothing to reset.
        $second = new RouteCacheInvalidator($router, $this->cacheDir, null, null, $marker);
        self::assertFalse($second->refreshIfStale());
        self::assertSame(2, $router->resets);

        // Another pod publishes: this worker rebuilds once; a worker that sees the same version after it only resets.
        $marker->versions[SharedVersionMarkerInterface::ROUTE_TABLE] = 'v-2';
        self::assertTrue($invalidator->refreshIfStale());
        self::assertTrue($second->refreshIfStale());
        self::assertSame(5, $router->resets);
    }

    /**
     * ZLJ-M-1: a rebuild that fails (database down) is retried on the next request, never recorded as applied.
     */
    public function testFailedRebuildIsRetriedOnTheNextRequest(): void
    {
        $marker                                                      = new InMemoryVersionMarker();
        $marker->versions[SharedVersionMarkerInterface::ROUTE_TABLE] = 'v-1';
        $router                                                      = new WarmableRouterForInvalidator();
        $router->failWarmUps                                         = 1;
        $invalidator                                                 = new RouteCacheInvalidator($router, $this->cacheDir, null, null, $marker);

        try {
            $invalidator->refreshIfStale();
            self::fail('The first rebuild fails.');
        } catch (RuntimeException $failure) {
            self::assertSame('storage down', $failure->getMessage());
        }
        self::assertTrue($invalidator->refreshIfStale(), 'The next request rebuilds.');
        self::assertSame('v-1', file_get_contents($this->cacheDir . '/' . RouteCacheInvalidator::APPLIED_FILE));

        $marker->versions[SharedVersionMarkerInterface::ROUTE_TABLE] = 'v-2';
        $router->failWarmUps                                         = 1;
        try {
            $invalidator->refreshIfStale();
            self::fail('The rebuild of v-2 fails.');
        } catch (RuntimeException) {
        }
        self::assertTrue($invalidator->refreshIfStale(), 'Still stale after the failure: retried.');
        self::assertFalse($invalidator->refreshIfStale());
        self::assertSame('v-2', file_get_contents($this->cacheDir . '/' . RouteCacheInvalidator::APPLIED_FILE));

        $router->failWarmUps = 1;
        try {
            $invalidator->invalidate();
            self::fail('The local rebuild fails.');
        } catch (RuntimeException) {
        }
        self::assertTrue($invalidator->refreshIfStale(), 'The version published before the failed rebuild is applied on the next request.');
    }

    public function testInvalidatePublishesThroughTheMarker(): void
    {
        $marker      = new InMemoryVersionMarker();
        $invalidator = new RouteCacheInvalidator(new ResettableRouterForInvalidator(), $this->cacheDir, null, null, $marker);

        $invalidator->invalidate();

        $published = $marker->versions[SharedVersionMarkerInterface::ROUTE_TABLE] ?? null;
        self::assertIsString($published);
        self::assertSame($published, $invalidator->currentVersion());
        self::assertSame($published, file_get_contents($this->cacheDir . '/' . RouteCacheInvalidator::APPLIED_FILE));
        self::assertFalse($invalidator->refreshIfStale());

        // An evicted marker (cache pool) reads as null: the worker resets once, the compiled routes stay.
        $marker->versions = [];
        self::assertTrue($invalidator->refreshIfStale());
        self::assertSame($published, file_get_contents($this->cacheDir . '/' . RouteCacheInvalidator::APPLIED_FILE));
    }

    public function testUnreadableMarkerKeepsTheRoutesOfThisWorker(): void
    {
        $marker                                                      = new InMemoryVersionMarker();
        $marker->versions[SharedVersionMarkerInterface::ROUTE_TABLE] = 'v1';
        $logger                                                      = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('RoutingKit: unable to read the route table version ({error}), routes kept.');
        $router      = new ResettableRouterForInvalidator();
        $invalidator = new RouteCacheInvalidator($router, $this->cacheDir, $logger, null, $marker);
        self::assertTrue($invalidator->refreshIfStale());

        $marker->fail = true;
        self::assertFalse($invalidator->refreshIfStale(), 'Read failure: the routes this worker has are kept.');
    }

    public function testRebuildGoesOnWhenTheLockIsHeld(): void
    {
        $marker                                                      = new InMemoryVersionMarker();
        $marker->versions[SharedVersionMarkerInterface::ROUTE_TABLE] = 'v1';
        @mkdir($this->cacheDir, 0777, true);
        $holder = fopen($this->cacheDir . '/' . RouteCacheInvalidator::LOCK_FILE, 'c+');
        self::assertIsResource($holder);
        self::assertTrue(flock($holder, LOCK_EX));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('RoutingKit: compiled routes lock not taken ({error}), rebuilding without it.');

        try {
            $invalidator = new RouteCacheInvalidator(new ResettableRouterForInvalidator(), $this->cacheDir, $logger, null, $marker, 0.0);
            self::assertTrue($invalidator->refreshIfStale());
        } finally {
            flock($holder, LOCK_UN);
            fclose($holder);
        }

        self::assertSame('v1', file_get_contents($this->cacheDir . '/' . RouteCacheInvalidator::APPLIED_FILE));
    }

    public function testVanishedMarkerDropsTheAppliedFile(): void
    {
        $marker      = new InMemoryVersionMarker();
        $invalidator = new RouteCacheInvalidator(new ResettableRouterForInvalidator(), $this->cacheDir, null, null, $marker);
        $invalidator->invalidate();
        self::assertFileExists($this->cacheDir . '/' . RouteCacheInvalidator::APPLIED_FILE);

        // An evicted cache item reads as null: the next invalidation that cannot publish leaves no stale applied file.
        $marker->versions    = [];
        $marker->failPublish = true;
        $invalidator->invalidate();
        self::assertFileDoesNotExist($this->cacheDir . '/' . RouteCacheInvalidator::APPLIED_FILE);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->removeDir($path);
            } elseif (is_file($path)) {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}

final class WarmableRouterForInvalidator implements RouterInterface, WarmableInterface
{
    /**
     * @var list<string>
     */
    public array $warmUps = [];

    public int $failWarmUps = 0;

    private RequestContext $context;

    public function __construct()
    {
        $this->context = new RequestContext();
    }

    public function setContext(RequestContext $context): void
    {
        $this->context = $context;
    }

    public function getContext(): RequestContext
    {
        return $this->context;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
    {
        return '/generated';
    }

    /**
     * @return array<string, mixed>
     */
    public function match(string $pathinfo): array
    {
        return [];
    }

    public function getRouteCollection(): RouteCollection
    {
        return new RouteCollection();
    }

    public function warmUp(string $cacheDir, ?string $buildDir = null): array
    {
        if ($this->failWarmUps > 0) {
            --$this->failWarmUps;

            throw new RuntimeException('storage down');
        }
        $this->warmUps[] = $cacheDir;

        return [];
    }
}

final class ResettableRouterForInvalidator implements RouterInterface, ResetInterface
{
    public int $resets = 0;

    private RequestContext $context;

    public function __construct()
    {
        $this->context = new RequestContext();
    }

    public function reset(): void
    {
        ++$this->resets;
    }

    public function setContext(RequestContext $context): void
    {
        $this->context = $context;
    }

    public function getContext(): RequestContext
    {
        return $this->context;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
    {
        return '/generated';
    }

    /**
     * @return array<string, mixed>
     */
    public function match(string $pathinfo): array
    {
        return [];
    }

    public function getRouteCollection(): RouteCollection
    {
        return new RouteCollection();
    }
}

/**
 * In-memory marker for the tests (one process stands for several hosts).
 */
final class InMemoryVersionMarker implements SharedVersionMarkerInterface
{
    /** @var array<string, string> */
    public array $versions = [];

    public bool $fail = false;

    public bool $failPublish = false;

    private int $sequence = 0;

    public function current(string $name): ?string
    {
        if ($this->fail) {
            throw new RuntimeException('marker down');
        }

        return $this->versions[$name] ?? null;
    }

    public function currentAll(array $names): array
    {
        if ($this->fail) {
            throw new RuntimeException('marker down');
        }

        $versions = [];
        foreach ($names as $name) {
            $versions[$name] = $this->versions[$name] ?? null;
        }

        return $versions;
    }

    public function publish(string $name): string
    {
        if ($this->fail || $this->failPublish) {
            throw new RuntimeException('marker down');
        }

        return $this->versions[$name] = 'v' . (++$this->sequence);
    }
}
