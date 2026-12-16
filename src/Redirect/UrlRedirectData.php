<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Redirect;

/**
 * What a caller asks {@see UrlRedirectManagerInterface::save()} to store (since 1.17.0): plain values, validated by the
 * manager exactly like a panel submission. `version` (since 1.21.0) is the optimistic version the caller read: when
 * set, the save is refused with a StaleVersionException (409 CONFLICT_001 on the admin routes) if the stored row moved
 * on since.
 */
final readonly class UrlRedirectData
{
    public function __construct(
        public string $sourcePath,
        public string $targetUrl,
        public int $statusCode = 301,
        public bool $enabled = true,
        public string $note = '',
        public ?int $version = null,
    ) {
    }
}
