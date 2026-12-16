<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Infrastructure\VersionMarker;

use Nowo\RoutingKitBundle\Application\Port\SharedVersionMarkerInterface;
use RuntimeException;

use function bin2hex;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function is_file;
use function mkdir;
use function preg_match;
use function random_bytes;
use function rename;
use function sprintf;
use function tempnam;
use function trim;
use function unlink;

/**
 * Default {@see SharedVersionMarkerInterface}: one file per marker (`nowo_routing_kit_<name>.version`) in a directory
 * shared by the workers of one host (the kernel cache directory). Written atomically (temporary file + rename).
 *
 * It only reaches the workers that share the directory: several hosts or pods use the Doctrine or the cache pool
 * adapter. Stateless.
 */
final readonly class FilesystemVersionMarker implements SharedVersionMarkerInterface
{
    public function __construct(
        private string $directory,
    ) {
    }

    public function current(string $name): ?string
    {
        $raw = @file_get_contents($this->file($name));
        if ($raw === false) {
            return null;
        }

        $version = trim($raw);

        return $version !== '' ? $version : null;
    }

    public function currentAll(array $names): array
    {
        $versions = [];
        foreach ($names as $name) {
            $versions[$name] = $this->current($name);
        }

        return $versions;
    }

    public function publish(string $name): string
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new RuntimeException(sprintf('Unable to create the version marker directory "%s".', $this->directory));
        }

        $version = bin2hex(random_bytes(16));
        $tmp     = @tempnam($this->directory, 'rkv');
        if ($tmp !== false && @file_put_contents($tmp, $version) !== false && @rename($tmp, $this->file($name))) {
            return $version;
        }

        if ($tmp !== false && is_file($tmp)) {
            @unlink($tmp); // @codeCoverageIgnore
        }

        throw new RuntimeException(sprintf('Unable to write the version marker "%s".', $this->file($name)));
    }

    /**
     * Path of the marker file (`<directory>/nowo_routing_kit_<name>.version`).
     */
    public function file(string $name): string
    {
        if (preg_match('/^[a-z0-9_]{1,64}$/', $name) !== 1) {
            throw new RuntimeException(sprintf('Invalid version marker name "%s".', $name));
        }

        return $this->directory . '/nowo_routing_kit_' . $name . '.version';
    }
}
