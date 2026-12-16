<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Integration\SharedStorage;

use Nowo\RoutingKitBundle\Infrastructure\Doctrine\DoctrineRoutePathStorage;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\DoctrineUrlRedirectStorage;
use Nowo\RoutingKitBundle\Model\RoutePathDefinition;
use Nowo\RoutingKitBundle\Model\UrlRedirect;
use Nowo\RoutingKitBundle\Service\RoutePathManager;
use Nowo\RoutingKitBundle\Storage\RoutePathStorageInterface;
use Nowo\RoutingKitBundle\Storage\UrlRedirectStorageInterface;
use Nowo\RoutingKitBundle\Tests\Integration\SharedStorage\App\SharedStorageTestKernel;
use Nowo\RoutingKitBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

use function htmlspecialchars;
use function mkdir;
use function preg_match;
use function preg_quote;
use function sys_get_temp_dir;
use function uniqid;

/**
 * Several pods, one database (Beacon spec 298 FR-002): two kernels with their own cache directories share the Doctrine
 * backend and the Doctrine version marker. Each kernel is kept alive and driven through `http_kernel` directly, so the
 * services resetter never runs between its requests (FrankenPHP worker mode, kernel reset false). An edit made through
 * the panel of one kernel is served by the other kernel on its next request after the marker moved; a stale edit
 * answers 409 CONFLICT_001 (REQ-RUNTIME-003).
 */
#[Group('databases')]
final class RoutePathsSharedStorageTest extends TestCase
{
    private string $baseDir;

    /** @var array<string, SharedStorageTestKernel> */
    private array $kernels = [];

    /** @var array<string, array<string, string>> */
    private array $cookies = [];

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir() . '/rk_shared_' . uniqid('', true);
        mkdir($this->baseDir, 0777, true);
        TestDatabase::fresh($this->baseDir . '/shared.sqlite')->close();
    }

    protected function tearDown(): void
    {
        foreach ($this->kernels as $kernel) {
            $kernel->shutdown();
        }
        (new Filesystem())->remove($this->baseDir);
    }

    public function testEditIsVisibleToAnotherKernel(): void
    {
        $row = $this->paths('A')->save(new RoutePathDefinition('rk_shared_page', 'en', '/hello'));

        self::assertSame('page:en', $this->request('B', 'GET', '/hello')->getContent(), 'Pod B serves the stored path.');
        self::assertSame(404, $this->request('B', 'GET', '/bonjour')->getStatusCode());

        $form = (string) $this->request('A', 'GET', '/_routing/edit/' . $row->id)->getContent();
        self::assertSame('1', $this->field($form, 'version'), 'The edit form carries the optimistic version.');
        $saved = $this->request('A', 'POST', '/_routing/edit/' . $row->id, $this->pathForm($form, '/bonjour'));
        self::assertSame(302, $saved->getStatusCode());

        // Pod B never saw the edit event: only the shared marker moved.
        self::assertSame('page:en', $this->request('B', 'GET', '/bonjour')->getContent(), 'Pod B serves the edit on its next request.');
        self::assertSame(404, $this->request('B', 'GET', '/hello')->getStatusCode());
        self::assertSame('page:en', $this->request('A', 'GET', '/bonjour')->getContent());

        // And back, many times: every edit reaches the other pod on its next request.
        for ($i = 0; $i < 5; ++$i) {
            $current = $this->paths('B')->findById((string) $row->id);
            self::assertInstanceOf(RoutePathDefinition::class, $current);
            $path = '/p' . $i;
            $this->paths($i % 2 === 0 ? 'B' : 'A')->save(new RoutePathDefinition('rk_shared_page', 'en', $path, id: $row->id, version: $current->version));
            $this->manager($i % 2 === 0 ? 'B' : 'A');
            self::assertSame('page:en', $this->request($i % 2 === 0 ? 'A' : 'B', 'GET', $path)->getContent(), 'edit #' . $i);
        }
    }

    /**
     * ZLJ-M-1: the database fails while pod B rebuilds its routes. That request fails; the next one, with the database
     * back, serves the edit (the worker is never stuck on "Do not add the RoutingKit loader twice").
     */
    public function testFailedRebuildIsRetriedOnTheNextRequest(): void
    {
        $row = $this->paths('A')->save(new RoutePathDefinition('rk_shared_page', 'en', '/hello'));
        self::assertSame('page:en', $this->request('B', 'GET', '/hello')->getContent());

        $current = $this->paths('A')->findById((string) $row->id);
        self::assertInstanceOf(RoutePathDefinition::class, $current);
        $this->paths('A')->save(new RoutePathDefinition('rk_shared_page', 'en', '/bonjour', id: $row->id, version: $current->version));
        $this->manager('A');

        $admin = TestDatabase::connect(TestDatabase::params($this->baseDir . '/shared.sqlite'));
        $admin->executeStatement('ALTER TABLE routing_kit_path RENAME TO routing_kit_path_away');
        try {
            self::assertSame(500, $this->request('B', 'GET', '/bonjour')->getStatusCode(), 'The rebuild fails while the table is gone.');
        } finally {
            $admin->executeStatement('ALTER TABLE routing_kit_path_away RENAME TO routing_kit_path');
            $admin->close();
        }

        self::assertSame('page:en', $this->request('B', 'GET', '/bonjour')->getContent(), 'The next request rebuilds and serves the edit.');
        self::assertSame(404, $this->request('B', 'GET', '/hello')->getStatusCode());
    }

    public function testRedirectIsVisibleToAnotherKernel(): void
    {
        $this->paths('A')->save(new RoutePathDefinition('rk_shared_page', 'en', '/hello'));
        self::assertSame(404, $this->request('B', 'GET', '/old-page')->getStatusCode(), 'Pod B caches the empty redirect map.');

        $form  = (string) $this->request('A', 'GET', '/_routing/redirects/new')->getContent();
        $saved = $this->request('A', 'POST', '/_routing/redirects/new', ['url_redirect' => [
            'source_path' => '/old-page',
            'target_url'  => '/hello',
            'status_code' => '301',
            'enabled'     => '1',
            'note'        => '',
            'version'     => '',
            '_csrf_token' => $this->field($form, 'url_redirect[_csrf_token]'),
        ]]);
        self::assertSame(302, $saved->getStatusCode());

        $redirect = $this->request('B', 'GET', '/old-page');
        self::assertSame(301, $redirect->getStatusCode(), 'Pod B reads the redirect another pod created on its next request.');
        self::assertSame('/hello', $redirect->headers->get('Location'));
    }

    public function testStaleEditAnswersConflict(): void
    {
        $row = $this->paths('A')->save(new RoutePathDefinition('rk_shared_page', 'en', '/hello'));

        // Two editors open the same row on two pods (version 1), then both save.
        $formA = (string) $this->request('A', 'GET', '/_routing/edit/' . $row->id)->getContent();
        $formB = (string) $this->request('B', 'GET', '/_routing/edit/' . $row->id)->getContent();
        self::assertSame(302, $this->request('A', 'POST', '/_routing/edit/' . $row->id, $this->pathForm($formA, '/first'))->getStatusCode());

        $stale = $this->request('B', 'POST', '/_routing/edit/' . $row->id, $this->pathForm($formB, '/second'));
        self::assertSame(409, $stale->getStatusCode());
        self::assertSame('CONFLICT_001', $stale->headers->get('X-Conflict-Code'));
        self::assertSame('1', $stale->headers->get('Retry-After'));
        self::assertSame('/first', $this->paths('B')->findById((string) $row->id)?->path, 'No lost update.');

        // Redirects: the same rule.
        $redirects = $this->redirects('A');
        $created   = $redirects->save((new UrlRedirect())->setSourcePath('/old')->setTargetUrl('/first'));
        $editA     = (string) $this->request('A', 'GET', '/_routing/redirects/' . $created->getId() . '/edit')->getContent();
        $editB     = (string) $this->request('B', 'GET', '/_routing/redirects/' . $created->getId() . '/edit')->getContent();
        self::assertSame(302, $this->request('A', 'POST', '/_routing/redirects/' . $created->getId() . '/edit', $this->redirectForm($editA, '/a'))->getStatusCode());
        $staleRedirect = $this->request('B', 'POST', '/_routing/redirects/' . $created->getId() . '/edit', $this->redirectForm($editB, '/b'));
        self::assertSame(409, $staleRedirect->getStatusCode());
        self::assertSame('CONFLICT_001', $staleRedirect->headers->get('X-Conflict-Code'));
        self::assertSame('/a', $redirects->findById((string) $created->getId())?->getTargetUrl());
    }

    /**
     * @return array<string, mixed>
     */
    private function pathForm(string $html, string $path): array
    {
        return [
            'route_name'      => 'rk_shared_page',
            'locale'          => 'en',
            'path'            => $path,
            'canonical_style' => 'without_prefix',
            'trailing_slash'  => 'omit',
            'alias_mode'      => 'redirect',
            'enabled'         => '1',
            'version'         => $this->field($html, 'version'),
            '_csrf_token'     => $this->field($html, '_csrf_token'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function redirectForm(string $html, string $target): array
    {
        return ['url_redirect' => [
            'source_path' => '/old',
            'target_url'  => $target,
            'status_code' => '301',
            'enabled'     => '1',
            'note'        => '',
            'version'     => $this->field($html, 'url_redirect[version]'),
            '_csrf_token' => $this->field($html, 'url_redirect[_csrf_token]'),
        ]];
    }

    private function field(string $html, string $name): string
    {
        $pattern = '/name="' . preg_quote(htmlspecialchars($name), '/') . '"[^>]*value="([^"]*)"/';
        self::assertSame(1, preg_match($pattern, $html, $m), 'Field ' . $name . ' rendered.');

        return $m[1];
    }

    private function kernel(string $pod): SharedStorageTestKernel
    {
        if (!isset($this->kernels[$pod])) {
            mkdir($this->baseDir . '/' . $pod, 0777, true);
            $kernel = new SharedStorageTestKernel($this->baseDir . '/' . $pod, TestDatabase::params($this->baseDir . '/shared.sqlite'), $pod);
            $kernel->boot();
            $this->kernels[$pod] = $kernel;
            $this->cookies[$pod] = [];
        }

        return $this->kernels[$pod];
    }

    private function paths(string $pod): DoctrineRoutePathStorage
    {
        $storage = $this->container($pod)->get(RoutePathStorageInterface::class);
        self::assertInstanceOf(DoctrineRoutePathStorage::class, $storage);

        return $storage;
    }

    private function redirects(string $pod): DoctrineUrlRedirectStorage
    {
        $storage = $this->container($pod)->get(UrlRedirectStorageInterface::class);
        self::assertInstanceOf(DoctrineUrlRedirectStorage::class, $storage);

        return $storage;
    }

    /**
     * What the panel does after a direct storage write: publishes the route table version.
     */
    private function manager(string $pod): void
    {
        $manager = $this->container($pod)->get(RoutePathManager::class);
        self::assertInstanceOf(RoutePathManager::class, $manager);
        $manager->clearCache();
    }

    private function container(string $pod): ContainerInterface
    {
        $container = $this->kernel($pod)->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        return $container;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function request(string $pod, string $method, string $uri, array $parameters = []): Response
    {
        $http = $this->kernel($pod)->getContainer()->get('http_kernel');
        self::assertInstanceOf(HttpKernelInterface::class, $http);
        self::assertInstanceOf(TerminableInterface::class, $http);

        $request  = Request::create($uri, $method, $parameters, $this->cookies[$pod]);
        $response = $http->handle($request);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->cookies[$pod][$cookie->getName()] = (string) $cookie->getValue();
        }
        $http->terminate($request, $response);

        return $response;
    }
}
