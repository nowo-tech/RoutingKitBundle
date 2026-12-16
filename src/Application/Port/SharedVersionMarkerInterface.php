<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Application\Port;

/**
 * Port: a version marker shared by every worker, kernel and host that serves the same routing data (since 1.21.0).
 *
 * A writer publishes a new opaque version after it changed the route paths ({@see self::ROUTE_TABLE}) or the URL
 * redirects ({@see self::URL_REDIRECTS}); every reader compares the current version with the one it built its route
 * table or redirect map from, at the start of each main request, and rebuilds when they differ. A FrankenPHP worker
 * kept alive without the services resetter therefore serves an edit made by another worker, another kernel or another
 * host on its next request after the marker moved.
 *
 * Adapters: a file in the kernel cache directory (default; one host), a database row (Doctrine DBAL) or a PSR-6 cache
 * pool (Redis, Memcached…). Implementations hold no per-request state.
 */
interface SharedVersionMarkerInterface
{
    /** Marker of the route path table. */
    public const ROUTE_TABLE = 'route_table';

    /** Marker of the operator URL redirects. */
    public const URL_REDIRECTS = 'url_redirects';

    /**
     * The version last published under that name, or null when none was published (or it is no longer stored).
     *
     * @phpstan-impure
     */
    public function current(string $name): ?string;

    /**
     * The versions of several markers in one read (one query, one cache round trip): name => version or null.
     *
     * @param list<string> $names
     *
     * @return array<string, string|null>
     *
     * @phpstan-impure
     */
    public function currentAll(array $names): array;

    /**
     * Stores a new random version (32 lowercase hex characters) under that name and returns it.
     */
    public function publish(string $name): string;
}
