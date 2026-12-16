<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Unit\Routing;

use Nowo\RoutingKitBundle\Discovery\RoutableControllerDiscovery;
use Nowo\RoutingKitBundle\Locale\ConfigurableLocaleProvider;
use Nowo\RoutingKitBundle\Model\CanonicalStyle;
use Nowo\RoutingKitBundle\Model\RoutePathDefinition;
use Nowo\RoutingKitBundle\Model\TrailingSlashStyle;
use Nowo\RoutingKitBundle\Routing\DbRouteLoader;
use Nowo\RoutingKitBundle\Routing\PublicPathResolver;
use Nowo\RoutingKitBundle\Storage\FilesystemRoutePathStorage;
use Nowo\RoutingKitBundle\Storage\RoutePathStorageInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use const JSON_THROW_ON_ERROR;

final class DbRouteLoaderTest extends TestCase
{
    private string $file;
    private string $dir;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/rk_loader_' . uniqid('', true) . '.json';
        $this->dir  = sys_get_temp_dir() . '/rk_loader_ctrl_' . uniqid('', true);
        mkdir($this->dir);
        file_put_contents($this->dir . '/PageController.php', <<<'PHP'
<?php
namespace App\Controller;
use Nowo\RoutingKitBundle\Attribute\Routable;
use Nowo\RoutingKitBundle\Attribute\RouteParam;
class PageController {
    #[Routable(name: 'app_about', params: [
        new RouteParam('slug', required: true, requirement: '[a-z0-9-]+'),
        new RouteParam('format', required: false, enum: ['html', 'json']),
    ])]
    public function about(): void {}
}
PHP);
        file_put_contents($this->dir . '/HomeController.php', <<<'PHP'
<?php
namespace App\Controller;
use Nowo\RoutingKitBundle\Attribute\Routable;
class HomeController {
    #[Routable(name: 'app_home')]
    public function index(): void {}
}
PHP);
        if (!class_exists('App\\Controller\\PageController')) {
            require_once $this->dir . '/PageController.php';
        }
        if (!class_exists('App\\Controller\\HomeController')) {
            require_once $this->dir . '/HomeController.php';
        }
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        @unlink($this->dir . '/PageController.php');
        @unlink($this->dir . '/HomeController.php');
        @rmdir($this->dir);
    }

    public function testLoadsCanonicalLocaleRoutes(): void
    {
        $storage = new FilesystemRoutePathStorage($this->file);
        $storage->save(new RoutePathDefinition(
            'app_about',
            'en',
            '/about',
            CanonicalStyle::WithoutPrefix,
        ));

        $locales   = new ConfigurableLocaleProvider('en', ['en', 'es']);
        $resolver  = new PublicPathResolver($storage, $locales);
        $discovery = new RoutableControllerDiscovery([$this->dir]);
        $loader    = new DbRouteLoader($storage, $locales, $resolver, $discovery, true);

        self::assertTrue($loader->supports('.', 'nowo_routing_kit'));
        $collection = $loader->load('.', 'nowo_routing_kit');

        self::assertNull($collection->get('app_about'));
        self::assertNotNull($collection->get('app_about.en'));
        self::assertSame('/about', $collection->get('app_about.en')->getPath());
        self::assertSame('app_about', $collection->get('app_about.en')->getDefault('_canonical_route'));
        self::assertSame('en', $collection->get('app_about.en')->getDefault('_locale'));
        self::assertNotNull($collection->get('app_about.es'));
        self::assertSame('/es/about', $collection->get('app_about.es')->getPath());
        self::assertSame('[a-z0-9-]+', $collection->get('app_about.en')->getRequirement('slug'));
        self::assertSame('html|json', $collection->get('app_about.en')->getRequirement('format'));
    }

    public function testSupportsReturnsFalseForOtherTypes(): void
    {
        $storage   = new FilesystemRoutePathStorage($this->file);
        $locales   = new ConfigurableLocaleProvider('en', ['en']);
        $resolver  = new PublicPathResolver($storage, $locales);
        $discovery = new RoutableControllerDiscovery([$this->dir]);
        $loader    = new DbRouteLoader($storage, $locales, $resolver, $discovery);

        self::assertFalse($loader->supports('.', 'yaml'));
    }

    public function testUsesAllowlistedControllerOverrideAndPrefixedRootWhenUnprefixedDisabled(): void
    {
        $storage = new FilesystemRoutePathStorage($this->file);
        $storage->save(new RoutePathDefinition(
            routeName: 'app_home',
            locale: 'en',
            path: '/',
            canonicalStyle: CanonicalStyle::WithPrefix,
            trailingSlash: TrailingSlashStyle::Keep,
            controller: 'App\\Controller\\HomeController::index',
        ));

        $locales   = new ConfigurableLocaleProvider('en', ['en', 'es']);
        $resolver  = new PublicPathResolver($storage, $locales);
        $discovery = new RoutableControllerDiscovery([$this->dir]);
        $loader    = new DbRouteLoader($storage, $locales, $resolver, $discovery, false, true);

        $collection = $loader->load('.', 'nowo_routing_kit');

        self::assertNotNull($collection->get('app_home.en'));
        self::assertNull($collection->get('app_home'));
        self::assertSame('/en/', $collection->get('app_home.en')->getPath());
        self::assertSame('App\\Controller\\HomeController::index', $collection->get('app_home.en')->getDefault('_controller'));
        self::assertSame('app_home', $collection->get('app_home.en')->getDefault('_canonical_route'));
    }

    public function testIgnoresNonAllowlistedControllerOverrideEvenWhenEnabled(): void
    {
        $storage = new FilesystemRoutePathStorage($this->file);
        $storage->save(new RoutePathDefinition(
            routeName: 'app_home',
            locale: 'en',
            path: '/',
            controller: 'App\\Controller\\OverrideController::__invoke',
        ));

        $locales   = new ConfigurableLocaleProvider('en', ['en']);
        $resolver  = new PublicPathResolver($storage, $locales);
        $discovery = new RoutableControllerDiscovery([$this->dir]);
        $loader    = new DbRouteLoader($storage, $locales, $resolver, $discovery, true, true);

        $collection = $loader->load('.', 'nowo_routing_kit');

        self::assertSame(
            'App\\Controller\\HomeController::index',
            $collection->get('app_home.en')?->getDefault('_controller'),
        );
    }

    public function testSkipsUnsafeStoredPaths(): void
    {
        $storage = new FilesystemRoutePathStorage($this->file);
        file_put_contents($this->file, json_encode([[
            'id'         => 'rk_evil',
            'route_name' => 'app_home',
            'locale'     => 'en',
            'path'       => '//evil.example',
            'enabled'    => true,
        ]], JSON_THROW_ON_ERROR));

        $locales   = new ConfigurableLocaleProvider('en', ['en']);
        $resolver  = new PublicPathResolver($storage, $locales);
        $discovery = new RoutableControllerDiscovery([$this->dir]);
        $loader    = new DbRouteLoader($storage, $locales, $resolver, $discovery);

        $collection = $loader->load('.', 'nowo_routing_kit');

        self::assertNull($collection->get('app_home.en'));
    }

    public function testSkipsResolvedPathsThatBecomeUnsafe(): void
    {
        $storage = new FilesystemRoutePathStorage($this->file);
        $storage->save(new RoutePathDefinition(
            routeName: 'app_home',
            locale: 'en',
            path: '/',
        ));

        $locales   = new ConfigurableLocaleProvider('en', ['en', '..']);
        $resolver  = new PublicPathResolver($storage, $locales);
        $discovery = new RoutableControllerDiscovery([$this->dir]);
        $loader    = new DbRouteLoader($storage, $locales, $resolver, $discovery);

        $collection = $loader->load('.', 'nowo_routing_kit');

        self::assertNotNull($collection->get('app_home.en'));
        self::assertNull($collection->get('app_home...'));
    }

    public function testIgnoresOverrideWhenRouteIsNotDiscoverable(): void
    {
        $storage = new FilesystemRoutePathStorage($this->file);
        file_put_contents($this->file, json_encode([[
            'id'         => 'rk_unknown',
            'route_name' => 'missing_route',
            'locale'     => 'en',
            'path'       => '/ghost',
            'enabled'    => true,
            'controller' => 'Evil\\Controller::hack',
        ]], JSON_THROW_ON_ERROR));

        $locales   = new ConfigurableLocaleProvider('en', ['en']);
        $resolver  = new PublicPathResolver($storage, $locales);
        $discovery = new RoutableControllerDiscovery([$this->dir]);
        $loader    = new DbRouteLoader($storage, $locales, $resolver, $discovery, true, true);

        $collection = $loader->load('.', 'nowo_routing_kit');

        self::assertNull($collection->get('missing_route.en'));
    }

    public function testLoadCannotRunTwice(): void
    {
        $storage = new FilesystemRoutePathStorage($this->file);
        $storage->save(new RoutePathDefinition('app_about', 'en', '/about'));

        $locales   = new ConfigurableLocaleProvider('en', ['en']);
        $resolver  = new PublicPathResolver($storage, $locales);
        $discovery = new RoutableControllerDiscovery([$this->dir]);
        $loader    = new DbRouteLoader($storage, $locales, $resolver, $discovery);

        $loader->load('.', 'nowo_routing_kit');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Do not add the RoutingKit loader twice.');

        $loader->load('.', 'nowo_routing_kit');
    }

    /**
     * ZLJ-M-1: a storage failure must not leave the loader "already loaded" for the rest of the worker's life.
     */
    public function testFailedLoadCanBeRetried(): void
    {
        $file = new FilesystemRoutePathStorage($this->file);
        $file->save(new RoutePathDefinition('app_about', 'en', '/about'));
        $storage = new class($file) implements RoutePathStorageInterface {
            public int $failures = 1;

            public function __construct(private readonly RoutePathStorageInterface $inner)
            {
            }

            public function all(): array
            {
                if ($this->failures > 0) {
                    --$this->failures;

                    throw new RuntimeException('database down');
                }

                return $this->inner->all();
            }

            public function find(string $routeName, string $locale): ?RoutePathDefinition
            {
                return $this->inner->find($routeName, $locale);
            }

            public function findById(string $id): ?RoutePathDefinition
            {
                return $this->inner->findById($id);
            }

            public function findByRouteName(string $routeName): array
            {
                return $this->inner->findByRouteName($routeName);
            }

            public function save(RoutePathDefinition $definition): RoutePathDefinition
            {
                return $this->inner->save($definition);
            }

            public function delete(string $id): void
            {
                $this->inner->delete($id);
            }

            public function replaceAll(array $definitions): array
            {
                return $this->inner->replaceAll($definitions);
            }
        };

        $locales = new ConfigurableLocaleProvider('en', ['en']);
        $loader  = new DbRouteLoader($storage, $locales, new PublicPathResolver($file, $locales), new RoutableControllerDiscovery([$this->dir]));

        try {
            $loader->load('.', 'nowo_routing_kit');
            self::fail('The first load fails.');
        } catch (RuntimeException $failure) {
            self::assertSame('database down', $failure->getMessage());
        }

        self::assertSame('/about', $loader->load('.', 'nowo_routing_kit')->get('app_about.en')?->getPath(), 'The next load serves the routes.');
    }

    public function testResetAllowsReloadingAfterPathChange(): void
    {
        $storage = new FilesystemRoutePathStorage($this->file);
        $saved   = $storage->save(new RoutePathDefinition('app_home', 'en', '/start'));

        $locales = new ConfigurableLocaleProvider('en', ['en']);
        $loader  = new DbRouteLoader($storage, $locales, new PublicPathResolver($storage, $locales), new RoutableControllerDiscovery([$this->dir]));

        self::assertSame('/start', $loader->load('.', 'nowo_routing_kit')->get('app_home.en')?->getPath());

        $storage->save(new RoutePathDefinition('app_home', 'en', '/welcome', id: $saved->id));
        $loader->reset();

        self::assertSame('/welcome', $loader->load('.', 'nowo_routing_kit')->get('app_home.en')?->getPath());
    }

    public function testSkipsDisabledAndControllerLessRoutes(): void
    {
        $storage = new FilesystemRoutePathStorage($this->file);
        $storage->save(new RoutePathDefinition(
            routeName: 'app_disabled',
            locale: 'en',
            path: '/disabled',
            enabled: false,
        ));
        $storage->save(new RoutePathDefinition(
            routeName: 'app_missing_controller',
            locale: 'en',
            path: '/missing-controller',
        ));

        $locales   = new ConfigurableLocaleProvider('en', ['en']);
        $resolver  = new PublicPathResolver($storage, $locales);
        $discovery = new RoutableControllerDiscovery([$this->dir]);
        $loader    = new DbRouteLoader($storage, $locales, $resolver, $discovery);

        $collection = $loader->load('.', 'nowo_routing_kit');

        self::assertNull($collection->get('app_disabled.en'));
        self::assertNull($collection->get('app_missing_controller.en'));
    }

    public function testSkipsLocalesWithoutResolvableDefinition(): void
    {
        $storage = new FilesystemRoutePathStorage($this->file);
        $storage->save(new RoutePathDefinition(
            routeName: 'app_about',
            locale: 'es',
            path: '/sobre/{slug}',
        ));

        $locales   = new ConfigurableLocaleProvider('en', ['en', 'es']);
        $resolver  = new PublicPathResolver($storage, $locales);
        $discovery = new RoutableControllerDiscovery([$this->dir]);
        $loader    = new DbRouteLoader($storage, $locales, $resolver, $discovery);

        $collection = $loader->load('.', 'nowo_routing_kit');

        self::assertNull($collection->get('app_about.en'));
        self::assertNotNull($collection->get('app_about.es'));
        self::assertSame('/es/sobre/{slug}', $collection->get('app_about.es')->getPath());
    }

    public function testIgnoresStoredControllerWhenOverrideDisabled(): void
    {
        $storage = new FilesystemRoutePathStorage($this->file);
        $storage->save(new RoutePathDefinition(
            routeName: 'app_home',
            locale: 'en',
            path: '/',
            controller: 'App\\Controller\\OverrideController::__invoke',
        ));

        $locales   = new ConfigurableLocaleProvider('en', ['en']);
        $resolver  = new PublicPathResolver($storage, $locales);
        $discovery = new RoutableControllerDiscovery([$this->dir]);
        $loader    = new DbRouteLoader($storage, $locales, $resolver, $discovery, true, false);

        $collection = $loader->load('.', 'nowo_routing_kit');

        self::assertSame(
            'App\\Controller\\HomeController::index',
            $collection->get('app_home.en')?->getDefault('_controller'),
        );
    }

    public function testAlwaysPrefixesWhenUnprefixedDefaultDisabled(): void
    {
        $storage = new FilesystemRoutePathStorage($this->file);
        $storage->save(new RoutePathDefinition(
            routeName: 'app_about',
            locale: 'en',
            path: '/about',
            canonicalStyle: CanonicalStyle::WithoutPrefix,
        ));

        $locales   = new ConfigurableLocaleProvider('en', ['en']);
        $resolver  = new PublicPathResolver($storage, $locales);
        $discovery = new RoutableControllerDiscovery([$this->dir]);
        $loader    = new DbRouteLoader($storage, $locales, $resolver, $discovery, false);

        $collection = $loader->load('.', 'nowo_routing_kit');

        self::assertSame('/en/about', $collection->get('app_about.en')?->getPath());
        self::assertNull($collection->get('app_about'));
    }
}
