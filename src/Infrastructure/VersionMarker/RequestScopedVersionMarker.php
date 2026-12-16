<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Infrastructure\VersionMarker;

use Nowo\RoutingKitBundle\Application\Port\SharedVersionMarkerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

use function array_key_exists;
use function in_array;
use function preg_match;

/**
 * The {@see SharedVersionMarkerInterface} the bundle services use (since 1.21.0), around the configured adapter:
 *
 * - Within a main request (from the first `kernel.request` listener to `kernel.terminate`), every marker is read once,
 *   in one read ({@see SharedVersionMarkerInterface::currentAll()}), and shared by the route table, the canonical
 *   redirects and the URL redirects. A read failure is kept for the request too, so an outage costs one read. Outside
 *   a request (CLI, Messenger) every call reads the adapter.
 * - A value that is not 32 lowercase hex characters (what publish() writes) reads as "no marker", with a warning: a
 *   corrupted marker never forces a rebuild on every request and never turns the redirects off.
 *
 * The memo is the only mutable state: request-scoped, emptied at the request boundary and by reset().
 */
final class RequestScopedVersionMarker implements SharedVersionMarkerInterface, EventSubscriberInterface, ResetInterface
{
    /** Before RouteTableFreshnessSubscriber (4096) and ConcurrencyConflictSubscriber (4097). */
    public const PRIORITY = 4098;

    private const NAMES = [self::ROUTE_TABLE, self::URL_REDIRECTS];

    private const VALID = '/^[0-9a-f]{32}$/';

    private bool $inRequest = false;

    /** @var array<string, string|null>|null */
    private ?array $memo = null;

    private ?Throwable $failure = null;

    public function __construct(
        private readonly SharedVersionMarkerInterface $inner,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST   => ['onKernelRequest', self::PRIORITY],
            KernelEvents::TERMINATE => ['onKernelTerminate', -2048],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $this->reset();
        // @igor-ignore - Request scope flag; cleared on kernel.terminate and by reset().
        $this->inRequest = true;
    }

    public function onKernelTerminate(TerminateEvent $event): void
    {
        $this->reset();
    }

    public function reset(): void
    {
        $this->inRequest = false;
        $this->memo      = null;
        $this->failure   = null;
    }

    public function current(string $name): ?string
    {
        if (!$this->inRequest || !in_array($name, self::NAMES, true)) {
            return $this->valid($name, $this->inner->current($name));
        }

        return $this->snapshot()[$name] ?? null;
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
        $version = $this->inner->publish($name);
        if ($this->memo !== null && array_key_exists($name, $this->memo)) {
            // This worker reads its own write for the rest of the request.
            // @igor-ignore - Request-scoped memo, emptied at the request boundary.
            $this->memo[$name] = $version;
        }

        return $version;
    }

    /**
     * @return array<string, string|null>
     */
    private function snapshot(): array
    {
        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        if ($this->memo === null) {
            try {
                $read = $this->inner->currentAll(self::NAMES);
            } catch (Throwable $failure) {
                // @igor-ignore - Request-scoped memo of a failed read, emptied at the request boundary.
                $this->failure = $failure;

                throw $failure;
            }

            $memo = [];
            foreach (self::NAMES as $name) {
                $memo[$name] = $this->valid($name, $read[$name] ?? null);
            }
            // @igor-ignore - Request-scoped memo, emptied at the request boundary.
            $this->memo = $memo;
        }

        return $this->memo;
    }

    private function valid(string $name, ?string $version): ?string
    {
        if ($version === null || preg_match(self::VALID, $version) === 1) {
            return $version;
        }

        $this->logger?->warning('RoutingKit: version marker "{name}" holds an invalid value, read as no marker.', ['name' => $name]);

        return null;
    }
}
