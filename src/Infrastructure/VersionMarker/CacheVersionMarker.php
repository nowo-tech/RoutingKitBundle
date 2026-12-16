<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Infrastructure\VersionMarker;

use Nowo\RoutingKitBundle\Application\Port\SharedVersionMarkerInterface;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;

use function array_keys;
use function bin2hex;
use function is_string;
use function preg_match;
use function random_bytes;
use function sprintf;

/**
 * {@see SharedVersionMarkerInterface} on a PSR-6 cache pool shared by every host (Redis, Memcached…): one item per
 * marker, without expiry. Reading it costs one cache round trip per request and no database query.
 *
 * An evicted item reads as null: every reader then sees a change once and rebuilds, which is safe. The pool must be
 * shared by every host (a filesystem or APCu pool is per host). Stateless.
 */
final readonly class CacheVersionMarker implements SharedVersionMarkerInterface
{
    public const KEY_PREFIX = 'nowo_routing_kit.version.';

    public function __construct(
        private CacheItemPoolInterface $pool,
    ) {
    }

    public function current(string $name): ?string
    {
        $item  = $this->pool->getItem($this->key($name));
        $value = $item->isHit() ? $item->get() : null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function currentAll(array $names): array
    {
        $keys = [];
        foreach ($names as $name) {
            $keys[$this->key($name)] = $name;
        }

        $versions = [];
        foreach ($names as $name) {
            $versions[$name] = null;
        }
        foreach ($this->pool->getItems(array_keys($keys)) as $key => $item) {
            $value = $item->isHit() ? $item->get() : null;
            if (isset($keys[$key]) && is_string($value) && $value !== '') {
                $versions[$keys[$key]] = $value;
            }
        }

        return $versions;
    }

    public function publish(string $name): string
    {
        $version = bin2hex(random_bytes(16));
        $item    = $this->pool->getItem($this->key($name));
        $item->set($version);
        $item->expiresAfter(null);
        if (!$this->pool->save($item)) {
            throw new RuntimeException(sprintf('Unable to store the version marker "%s" in the cache pool.', $name));
        }

        return $version;
    }

    private function key(string $name): string
    {
        if (preg_match('/^[a-z0-9_]{1,64}$/', $name) !== 1) {
            throw new RuntimeException(sprintf('Invalid version marker name "%s".', $name));
        }

        return self::KEY_PREFIX . $name;
    }
}
