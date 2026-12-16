<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Unit\Infrastructure\VersionMarker;

use Nowo\RoutingKitBundle\Application\Port\SharedVersionMarkerInterface;
use Nowo\RoutingKitBundle\Infrastructure\VersionMarker\RequestScopedVersionMarker;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

use function array_keys;
use function str_repeat;
use function strlen;

final class RequestScopedVersionMarkerTest extends TestCase
{
    private const A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public function testOneReadPerRequestSharedByEveryMarker(): void
    {
        $inner  = new CountingMarker([SharedVersionMarkerInterface::ROUTE_TABLE => self::A, SharedVersionMarkerInterface::URL_REDIRECTS => self::B]);
        $scoped = new RequestScopedVersionMarker($inner);

        $scoped->onKernelRequest($this->requestEvent(HttpKernelInterface::MAIN_REQUEST));
        self::assertSame(self::A, $scoped->current(SharedVersionMarkerInterface::ROUTE_TABLE));
        self::assertSame(self::B, $scoped->current(SharedVersionMarkerInterface::URL_REDIRECTS));
        self::assertSame(self::A, $scoped->current(SharedVersionMarkerInterface::ROUTE_TABLE));
        self::assertSame([SharedVersionMarkerInterface::ROUTE_TABLE => self::A, SharedVersionMarkerInterface::URL_REDIRECTS => self::B], $scoped->currentAll([SharedVersionMarkerInterface::ROUTE_TABLE, SharedVersionMarkerInterface::URL_REDIRECTS]));
        self::assertSame(1, $inner->reads, 'One read for the whole request.');

        // A sub-request keeps the scope; this worker reads its own publish.
        $scoped->onKernelRequest($this->requestEvent(HttpKernelInterface::SUB_REQUEST));
        $published = $scoped->publish(SharedVersionMarkerInterface::ROUTE_TABLE);
        self::assertSame($published, $scoped->current(SharedVersionMarkerInterface::ROUTE_TABLE));
        self::assertSame(1, $inner->reads);

        // The next request reads again.
        $scoped->onKernelTerminate(new TerminateEvent($this->createStub(HttpKernelInterface::class), new Request(), new Response()));
        $inner->versions[SharedVersionMarkerInterface::URL_REDIRECTS] = self::A;
        $scoped->onKernelRequest($this->requestEvent(HttpKernelInterface::MAIN_REQUEST));
        self::assertSame(self::A, $scoped->current(SharedVersionMarkerInterface::URL_REDIRECTS));
        self::assertSame(2, $inner->reads);

        self::assertSame([KernelEvents::REQUEST, KernelEvents::TERMINATE], array_keys(RequestScopedVersionMarker::getSubscribedEvents()));
    }

    public function testOutsideARequestEveryCallReadsTheAdapter(): void
    {
        $inner  = new CountingMarker([SharedVersionMarkerInterface::ROUTE_TABLE => self::A]);
        $scoped = new RequestScopedVersionMarker($inner);

        self::assertSame(self::A, $scoped->current(SharedVersionMarkerInterface::ROUTE_TABLE));
        self::assertSame(self::A, $scoped->current(SharedVersionMarkerInterface::ROUTE_TABLE));
        self::assertSame(2, $inner->singleReads);
        self::assertSame(0, $inner->reads);
        self::assertSame(32, strlen($scoped->publish(SharedVersionMarkerInterface::URL_REDIRECTS)));

        // A name the bundle does not know is read directly even within a request.
        $scoped->onKernelRequest($this->requestEvent(HttpKernelInterface::MAIN_REQUEST));
        self::assertNull($scoped->current('other'));
        self::assertSame(3, $inner->singleReads);
    }

    public function testAFailedReadIsKeptForTheRequest(): void
    {
        $inner       = new CountingMarker([]);
        $inner->fail = true;
        $scoped      = new RequestScopedVersionMarker($inner);
        $scoped->onKernelRequest($this->requestEvent(HttpKernelInterface::MAIN_REQUEST));

        foreach ([SharedVersionMarkerInterface::ROUTE_TABLE, SharedVersionMarkerInterface::URL_REDIRECTS] as $name) {
            try {
                $scoped->current($name);
                self::fail('The read fails.');
            } catch (RuntimeException $failure) {
                self::assertSame('marker down', $failure->getMessage());
            }
        }
        self::assertSame(1, $inner->reads, 'An outage costs one read per request.');

        $scoped->reset();
        $inner->fail = false;
        self::assertNull($scoped->current(SharedVersionMarkerInterface::ROUTE_TABLE));
    }

    public function testAnInvalidValueReadsAsNoMarker(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $inner  = new CountingMarker([SharedVersionMarkerInterface::ROUTE_TABLE => 'edited-by-hand', SharedVersionMarkerInterface::URL_REDIRECTS => str_repeat('A', 32)]);
        $scoped = new RequestScopedVersionMarker($inner, $logger);

        self::assertNull($scoped->current(SharedVersionMarkerInterface::ROUTE_TABLE));
        $scoped->onKernelRequest($this->requestEvent(HttpKernelInterface::MAIN_REQUEST));
        self::assertNull($scoped->current(SharedVersionMarkerInterface::URL_REDIRECTS), 'Upper case is not what publish() writes.');
        self::assertCount(3, $logger->messages);
        self::assertStringContainsString('invalid value', $logger->messages[0]);
    }

    private function requestEvent(int $type): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), new Request(), $type);
    }
}

/**
 * @internal
 */
final class CountingMarker implements SharedVersionMarkerInterface
{
    public int $reads = 0;

    public int $singleReads = 0;

    public bool $fail = false;

    /**
     * @param array<string, string> $versions
     */
    public function __construct(public array $versions)
    {
    }

    public function current(string $name): ?string
    {
        ++$this->singleReads;

        return $this->versions[$name] ?? null;
    }

    public function currentAll(array $names): array
    {
        ++$this->reads;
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
        return $this->versions[$name] = str_repeat('c', 32);
    }
}
