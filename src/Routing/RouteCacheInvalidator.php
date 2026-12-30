<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Routing;

use Closure;
use Nowo\RoutingKitBundle\Application\Port\SharedVersionMarkerInterface;
use Nowo\RoutingKitBundle\Infrastructure\VersionMarker\FilesystemVersionMarker;
use Nowo\RoutingKitBundle\Storage\FileLock;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Routing\Router as FrameworkRouter;
use Symfony\Component\HttpKernel\CacheWarmer\WarmableInterface;
use Symfony\Component\Routing\Router;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

use function file_get_contents;
use function file_put_contents;
use function get_debug_type;
use function is_dir;
use function is_file;
use function is_string;
use function mkdir;
use function rename;
use function rmdir;
use function scandir;
use function tempnam;
use function trim;
use function unlink;

use const LOCK_EX;

/**
 * Clears / warms the Symfony router cache after CRUD changes and keeps every worker's router in sync.
 *
 * Symfony's router memoizes its route collection, matcher and generator for the lifetime of the
 * process, which in long-running workers (FrankenPHP, RoadRunner, Swoole) spans many requests,
 * with or without `kernel.reset`. Each invalidation therefore publishes a new route-table version through the shared
 * version marker ({@see SharedVersionMarkerInterface}: a file in the cache directory by default, a database row or a
 * cache pool when several hosts or pods serve the same routes); {@see refreshIfStale()} (called on every main request)
 * compares it with the version this worker's router was built from and drops the memoized router state when they
 * differ.
 *
 * Since 1.21.0 the compiled router files of this kernel's cache directory are tied to the version they were built
 * from (`nowo_routing_kit_route_table.applied`): a kernel whose cache directory is not the writer's (another pod, a
 * fresh pod started from a warmed image) rebuilds them once, under a lock, before its workers reset their routers.
 */
final class RouteCacheInvalidator
{
    public const VERSION_FILE = 'nowo_routing_kit_route_table.version';

    /** Version of the shared marker the compiled router files of this cache directory were built from. */
    public const APPLIED_FILE = 'nowo_routing_kit_route_table.applied';

    public const LOCK_FILE = 'nowo_routing_kit_route_table.lock';

    private ?string $appliedVersion = null;

    private bool $versionKnown = false;

    private readonly SharedVersionMarkerInterface $versionMarker;

    /**
     * @param SharedVersionMarkerInterface|null $versionMarker shared route-table version (null = file in $cacheDir)
     * @param float $lockTimeout seconds a worker waits for another one rebuilding the compiled routes of the same cache directory
     */
    public function __construct(
        private readonly RouterInterface $router,
        private readonly string $cacheDir,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?DbRouteLoader $routeLoader = null,
        ?SharedVersionMarkerInterface $versionMarker = null,
        private readonly float $lockTimeout = 5.0,
    ) {
        $this->versionMarker = $versionMarker ?? new FilesystemVersionMarker($cacheDir);
    }

    public function invalidate(): void
    {
        $lock = $this->lock();

        try {
            $this->clearCompiledRoutes();
            $version = $this->publishVersion();
            $this->resetRouter();

            if ($this->router instanceof WarmableInterface) {
                $this->router->warmUp($this->cacheDir);
            }
            $this->writeApplied($version);
            // Recorded only once the routes were rebuilt: a failed rebuild is retried on the next request.
            $this->markApplied($version);
        } finally {
            $this->unlock($lock);
        }

        $this->logger?->info('RoutingKit: router cache invalidated.');
    }

    /**
     * Drops the in-memory router state when another worker (or this one) changed the route table
     * since this worker's router was built.
     *
     * The first call of a worker only records the current version, unless the compiled routes of this cache directory
     * were built from another version (a pod started from a warmed image, a pod that missed an edit while it was down):
     * they are rebuilt first.
     *
     * @return bool Whether the router state was reset
     */
    public function refreshIfStale(): bool
    {
        $current = $this->readVersion();

        if (!$this->versionKnown) {
            if ($current === null || $this->readApplied() === $current) {
                $this->markApplied($current);

                return false;
            }

            $this->syncCompiledRoutes($current);
            $this->resetRouter();
            $this->markApplied($current);

            return true;
        }

        if ($current === $this->appliedVersion) {
            return false;
        }

        // A rebuild that throws (storage down) leaves the applied version as it was: the next request retries it.
        if ($current !== null) {
            $this->syncCompiledRoutes($current);
        }
        $this->resetRouter();
        $this->markApplied($current);
        $this->logger?->info('RoutingKit: route table changed in another worker, router state reset.');

        return true;
    }

    private function markApplied(?string $version): void
    {
        // @igor-ignore - Per-worker route version tracking; synchronized via the shared version marker.
        $this->appliedVersion = $version;
        // @igor-ignore - Per-worker route version tracking; synchronized via the shared version marker.
        $this->versionKnown = true;
    }

    /**
     * Route-table version currently published by any worker (null until the first invalidation).
     */
    public function currentVersion(): ?string
    {
        return $this->readVersion();
    }

    public function getVersionFile(): string
    {
        return $this->cacheDir . '/' . self::VERSION_FILE;
    }

    /**
     * Rebuilds the compiled router files of this cache directory when they were built from another version than
     * $version. One worker rebuilds under the lock; the others wait for it and find them current.
     */
    private function syncCompiledRoutes(string $version): void
    {
        $lock = $this->lock();

        try {
            if ($this->readApplied() === $version) {
                return;
            }

            $this->clearCompiledRoutes();
            $this->resetRouter();
            if ($this->router instanceof WarmableInterface) {
                $this->router->warmUp($this->cacheDir);
            }
            $this->writeApplied($version);
            $this->logger?->info('RoutingKit: compiled routes rebuilt for route table version {version}.', ['version' => $version]);
        } finally {
            $this->unlock($lock);
        }
    }

    private function readVersion(): ?string
    {
        try {
            return $this->versionMarker->current(SharedVersionMarkerInterface::ROUTE_TABLE);
        } catch (Throwable $failure) {
            // Keep serving the routes this worker has; the next request reads the marker again.
            $this->logger?->warning('RoutingKit: unable to read the route table version ({error}), routes kept.', ['error' => $failure::class]);

            return $this->appliedVersion;
        }
    }

    private function publishVersion(): ?string
    {
        try {
            return $this->versionMarker->publish(SharedVersionMarkerInterface::ROUTE_TABLE);
        } catch (Throwable $failure) {
            $this->logger?->warning('RoutingKit: unable to publish the route table version ({error}), other workers keep their routes until restarted.', ['error' => $failure::class]);

            return $this->readVersion();
        }
    }

    private function readApplied(): ?string
    {
        $raw = @file_get_contents($this->cacheDir . '/' . self::APPLIED_FILE);
        if ($raw === false) {
            return null;
        }

        $version = trim($raw);

        return $version !== '' ? $version : null;
    }

    private function writeApplied(?string $version): void
    {
        $file = $this->cacheDir . '/' . self::APPLIED_FILE;
        if ($version === null) {
            if (is_file($file)) {
                @unlink($file);
            }

            return;
        }

        $tmp = @tempnam($this->cacheDir, 'rka');
        if ($tmp !== false && @file_put_contents($tmp, $version) !== false && @rename($tmp, $file)) {
            return;
        }

        // @codeCoverageIgnoreStart
        if ($tmp !== false && is_file($tmp)) {
            @unlink($tmp);
        }
        $this->logger?->warning('RoutingKit: unable to write "{file}", the compiled routes are rebuilt on the next change.', ['file' => $file]);
        // @codeCoverageIgnoreEnd
    }

    /**
     * @return resource|null the locked handle, null when the lock could not be taken (logged; work goes on unlocked)
     */
    private function lock()
    {
        if (!is_dir($this->cacheDir) && !@mkdir($this->cacheDir, 0775, true) && !is_dir($this->cacheDir)) {
            return null; // @codeCoverageIgnore
        }

        try {
            return FileLock::acquire($this->cacheDir . '/' . self::LOCK_FILE, LOCK_EX, $this->lockTimeout);
        } catch (Throwable $failure) {
            $this->logger?->warning('RoutingKit: compiled routes lock not taken ({error}), rebuilding without it.', ['error' => $failure::class]);

            return null;
        }
    }

    /**
     * @param resource|null $handle
     */
    private function unlock($handle): void
    {
        if ($handle !== null) {
            FileLock::release($handle);
        }
    }

    private function clearCompiledRoutes(): void
    {
        $candidates = [
            $this->cacheDir . '/url_generating_routes.php',
            $this->cacheDir . '/url_generating_routes.php.meta',
            $this->cacheDir . '/url_matching_routes.php',
            $this->cacheDir . '/url_matching_routes.php.meta',
            $this->cacheDir . '/url_generating_routes.php.meta.json',
            $this->cacheDir . '/url_matching_routes.php.meta.json',
        ];

        foreach ($candidates as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        foreach (['url_matching', 'url_generating'] as $subdir) {
            $path = $this->cacheDir . '/' . $subdir;
            if (is_dir($path)) {
                $this->removeDir($path);
            }
        }
    }

    private function resetRouter(): void
    {
        $this->routeLoader?->reset();

        $router = $this->router;
        if ($router instanceof DefaultLocaleRouter) {
            // default_locale_unprefixed: reset the decorated router and the decorator's twin memo.
            $router->clearTwinMemo();
            $router = $router->getInnerRouter();
        }

        if ($router instanceof ResetInterface) {
            $router->reset();

            return;
        }

        if ($router instanceof FrameworkRouter) {
            // Symfony exposes no public API to drop the memoized collection/matcher/generator, nor the
            // per-thread compiled-routes cache used when OPcache is disabled.
            $reset = Closure::bind(static function (FrameworkRouter $router): void {
                foreach (['collection', 'matcher', 'generator'] as $property) {
                    unset($router->{$property});
                }

                $cacheDir = $router->getOption('cache_dir');
                if (is_string($cacheDir)) {
                    // @igor-ignore - Only drops Symfony's per-process compiled routes, so stale ones are not served; no request data.
                    unset(self::$cache[$cacheDir . '/url_matching_routes.php'], self::$cache[$cacheDir . '/url_generating_routes.php']);
                }
            }, null, Router::class);
            $reset($router);

            return;
        }

        $this->logger?->warning('RoutingKit: router "{class}" cannot be rebuilt in-process; restart workers to apply path changes.', ['class' => get_debug_type($router)]);
    }

    private function removeDir(string $dir): void
    {
        $entries = scandir($dir);
        if ($entries === false) {
            return; // @codeCoverageIgnore
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->removeDir($path);
            } elseif (is_file($path)) {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}
