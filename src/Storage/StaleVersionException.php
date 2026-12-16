<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Storage;

use Nowo\RoutingKitBundle\EventSubscriber\ConcurrencyConflictSubscriber;
use Nowo\TransactionContract\TransientStorageFailure;

/**
 * Optimistic concurrency (since 1.21.0, REQ-RUNTIME-003 rule 4): the row was saved or deleted by another request after
 * the caller read it (its `version` is not the stored one), so the write was refused and nothing was stored.
 *
 * A {@see TransientStorageFailure}: the bundle's admin routes answer 409 + `X-Conflict-Code: CONFLICT_001` + Retry-After
 * ({@see ConcurrencyConflictSubscriber}); the client reloads the row and submits again. The message is generic; the
 * row id is kept in {@see $rowId} for the logs only.
 */
final class StaleVersionException extends TransientStorageFailure
{
    public const MESSAGE = 'The routing data was changed by another request. Reload it and try again.';

    public function __construct(
        public readonly string $rowId,
        public readonly ?int $expectedVersion,
        public readonly ?int $storedVersion,
    ) {
        parent::__construct(null, self::MESSAGE);
    }
}
