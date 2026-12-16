<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Unit\DependencyInjection;

use LogicException;
use Nowo\RoutingKitBundle\Application\Port\SharedVersionMarkerInterface;
use Nowo\RoutingKitBundle\Concurrency\StorageWriteLedger;
use Nowo\RoutingKitBundle\Controller\RoutingPanelController;
use Nowo\RoutingKitBundle\Controller\UrlRedirectPanelController;
use Nowo\RoutingKitBundle\DependencyInjection\Compiler\CopyCommandsPass;
use Nowo\RoutingKitBundle\DependencyInjection\Compiler\PanelAccessGuardPass;
use Nowo\RoutingKitBundle\DependencyInjection\Configuration;
use Nowo\RoutingKitBundle\DependencyInjection\RoutingKitExtension;
use Nowo\RoutingKitBundle\EventSubscriber\CanonicalRedirectSubscriber;
use Nowo\RoutingKitBundle\EventSubscriber\ConcurrencyConflictSubscriber;
use Nowo\RoutingKitBundle\EventSubscriber\RootRedirectSubscriber;
use Nowo\RoutingKitBundle\EventSubscriber\RoutePathAuditSubscriber;
use Nowo\RoutingKitBundle\EventSubscriber\RouteTableFreshnessSubscriber;
use Nowo\RoutingKitBundle\EventSubscriber\UrlRedirectSubscriber;
use Nowo\RoutingKitBundle\Infrastructure\Console\CopyStorageToDatabaseCommand;
use Nowo\RoutingKitBundle\Infrastructure\Console\CopyStorageToFilesystemCommand;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\DoctrineRoutePathStorage;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\DoctrineUrlRedirectStorage;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\RoutingKitSchema;
use Nowo\RoutingKitBundle\Infrastructure\Doctrine\RoutingKitSchemaListener;
use Nowo\RoutingKitBundle\Infrastructure\VersionMarker\CacheVersionMarker;
use Nowo\RoutingKitBundle\Infrastructure\VersionMarker\DoctrineVersionMarker;
use Nowo\RoutingKitBundle\Infrastructure\VersionMarker\FilesystemVersionMarker;
use Nowo\RoutingKitBundle\Infrastructure\VersionMarker\RequestScopedVersionMarker;
use Nowo\RoutingKitBundle\Locale\ConfigurableLocaleProvider;
use Nowo\RoutingKitBundle\Locale\LocaleProviderInterface;
use Nowo\RoutingKitBundle\Model\CanonicalStyle;
use Nowo\RoutingKitBundle\NowoRoutingKitBundle;
use Nowo\RoutingKitBundle\Panel\PanelView;
use Nowo\RoutingKitBundle\Redirect\LivePathCheckerInterface;
use Nowo\RoutingKitBundle\Redirect\LivePublicPaths;
use Nowo\RoutingKitBundle\Redirect\Message\RecordRedirectHitHandler;
use Nowo\RoutingKitBundle\Redirect\ProtectedPaths;
use Nowo\RoutingKitBundle\Redirect\UrlRedirectMatcher;
use Nowo\RoutingKitBundle\Redirect\UrlRedirectValidator;
use Nowo\RoutingKitBundle\Routing\DbRouteLoader;
use Nowo\RoutingKitBundle\Routing\RouteCacheInvalidator;
use Nowo\RoutingKitBundle\Security\AllowAllRoutingKitAccessChecker;
use Nowo\RoutingKitBundle\Security\PanelAccessGuard;
use Nowo\RoutingKitBundle\Security\RoutingKitAccessCheckerInterface;
use Nowo\RoutingKitBundle\Service\RoutePathImportExport;
use Nowo\RoutingKitBundle\Service\RoutePathManager;
use Nowo\RoutingKitBundle\Storage\FilesystemRoutePathStorage;
use Nowo\RoutingKitBundle\Storage\FilesystemUrlRedirectStorage;
use Nowo\RoutingKitBundle\Storage\RoutePathStorageInterface;
use Nowo\RoutingKitBundle\Storage\UrlRedirectStorageInterface;
use Nowo\RoutingKitBundle\Twig\RoutingKitTwigExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use stdClass;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

use function array_key_exists;
use function is_array;
use function str_repeat;

final class RoutingKitExtensionTest extends TestCase
{
    public function testLoadConfiguresDefaultsAndDefinitions(): void
    {
        $container = $this->createContainer();
        $extension = new RoutingKitExtension();

        $extension->load([[
            'default_locale' => 'es',
            'locales'        => ['es', 'en'],
            'storage'        => ['paths_file' => '/tmp/custom-paths.json'],
            'discovery'      => ['scan_dirs' => ['/app/src/Controller']],
            'panel'          => ['enabled' => true, 'path_prefix' => '/_admin/routing'],
            'redirects'      => [
                'canonical_enabled'    => false,
                'canonical_status'     => 308,
                'root_enabled'         => true,
                'root_canonical_style' => 'with_prefix',
                'root_home_path'       => '/home',
                'root_status'          => 307,
            ],
            'auto_invalidate_cache'       => false,
            'register_unprefixed_default' => false,
            'seo_kit_bridge'              => false,
        ]], $container);

        self::assertSame(Configuration::ALIAS, $extension->getAlias());
        self::assertSame('es', $container->getParameter('nowo.routing_kit.default_locale'));
        self::assertSame(['es', 'en'], $container->getParameter('nowo.routing_kit.locales'));
        self::assertSame('/tmp/custom-paths.json', $container->getParameter('nowo.routing_kit.storage.paths_file'));
        self::assertSame(['/app/src/Controller'], $container->getParameter('nowo.routing_kit.discovery.scan_dirs'));
        self::assertSame('/_admin/routing', $container->getParameter('nowo.routing_kit.panel.path_prefix'));
        self::assertFalse($container->getParameter('nowo.routing_kit.auto_invalidate_cache'));
        self::assertFalse($container->getParameter('nowo.routing_kit.register_unprefixed_default'));
        self::assertFalse($container->getParameter('nowo.routing_kit.seo_kit_bridge'));

        $localeProvider = $container->getDefinition(ConfigurableLocaleProvider::class);
        self::assertSame('es', $localeProvider->getArgument('$defaultLocale'));
        self::assertSame(['es', 'en'], $localeProvider->getArgument('$locales'));

        $storage = $container->getDefinition(FilesystemRoutePathStorage::class);
        self::assertSame('/tmp/custom-paths.json', $storage->getArgument('$filePath'));

        self::assertSame(
            FilesystemRoutePathStorage::class,
            (string) $container->getAlias(RoutePathStorageInterface::class),
        );
        self::assertSame(
            ConfigurableLocaleProvider::class,
            (string) $container->getAlias(LocaleProviderInterface::class),
        );

        $manager = $container->getDefinition(RoutePathManager::class);
        self::assertFalse($manager->getArgument('$autoInvalidateCache'));

        $loader = $container->getDefinition(DbRouteLoader::class);
        self::assertFalse($loader->getArgument('$registerUnprefixedDefault'));
        self::assertSame([[]], $loader->getTag('routing.loader'));

        $canonicalSubscriber = $container->getDefinition(CanonicalRedirectSubscriber::class);
        self::assertFalse($canonicalSubscriber->getArgument('$enabled'));
        self::assertSame(308, $canonicalSubscriber->getArgument('$redirectStatus'));

        $rootSubscriber = $container->getDefinition(RootRedirectSubscriber::class);
        self::assertTrue($rootSubscriber->getArgument('$enabled'));
        self::assertSame(CanonicalStyle::WithPrefix, $rootSubscriber->getArgument('$homeCanonicalStyle'));
        self::assertSame('/home', $rootSubscriber->getArgument('$homePath'));
        self::assertSame(307, $rootSubscriber->getArgument('$redirectStatus'));

        $controller = $container->getDefinition(RoutingPanelController::class);
        self::assertSame('/_admin/routing', $controller->getArgument('$pathPrefix'));
        self::assertTrue($controller->isPublic());
        self::assertFalse($controller->isAutoconfigured(), 'REQ-SF-004 rule 7: no routing.controller tag, routes are opt-in.');
        self::assertCount(2, $controller->getTag('controller.service_arguments'));

        $invalidator = $container->getDefinition(RouteCacheInvalidator::class);
        self::assertEquals(new Reference('router'), $invalidator->getArgument('$router'));
        self::assertSame('%kernel.cache_dir%', $invalidator->getArgument('$cacheDir'));
        self::assertEquals(
            new Reference(DbRouteLoader::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $invalidator->getArgument('$routeLoader'),
        );
        self::assertTrue($container->hasDefinition(RouteTableFreshnessSubscriber::class));
    }

    public function testWiresTheStorageLockTimeoutAndTheConflictAnswer(): void
    {
        $container = $this->createContainer();
        (new RoutingKitExtension())->load([[
            'storage'           => ['lock_timeout' => 0.5],
            'conflict_response' => ['status' => 503, 'retry_after' => 7],
            'url_redirects'     => ['enabled' => true],
        ]], $container);

        foreach ([FilesystemRoutePathStorage::class, FilesystemUrlRedirectStorage::class] as $store) {
            $definition = $container->getDefinition($store);
            self::assertSame(0.5, $definition->getArgument('$lockTimeout'));
            self::assertSame(StorageWriteLedger::class, (string) $definition->getArgument('$writeLedger'));
        }

        $subscriber = $container->getDefinition(ConcurrencyConflictSubscriber::class);
        self::assertSame(503, $subscriber->getArgument('$status'));
        self::assertSame(7, $subscriber->getArgument('$retryAfter'));
        self::assertTrue($container->hasDefinition(StorageWriteLedger::class));

        $disabled = $this->createContainer();
        (new RoutingKitExtension())->load([['enabled' => false]], $disabled);
        self::assertFalse($disabled->hasDefinition(ConcurrencyConflictSubscriber::class), 'A disabled bundle answers nothing.');
    }

    public function testLoadUsesCustomAliasesWhenConfigured(): void
    {
        $container = $this->createContainer();
        $container->setDefinition('app.locale_provider', new Definition());
        $container->setDefinition('app.path_storage', new Definition());

        $extension = new RoutingKitExtension();
        $extension->load([[
            'locale_provider' => 'app.locale_provider',
            'storage'         => ['path_storage' => 'app.path_storage'],
        ]], $container);

        self::assertSame('app.locale_provider', (string) $container->getAlias(LocaleProviderInterface::class));
        self::assertSame('app.path_storage', (string) $container->getAlias(RoutePathStorageInterface::class));
    }

    public function testLoadWiresLoggerTokenStorageAndExportKey(): void
    {
        $container = $this->createContainer();
        $container->setDefinition('logger', new Definition());
        $container->setDefinition('security.token_storage', new Definition());
        $container->setDefinition('security.authorization_checker', new Definition());

        $extension = new RoutingKitExtension();
        $extension->load([[
            'panel' => [
                'enabled'            => true,
                'role'               => 'ROLE_ADMIN',
                'export_signing_key' => 'routing-kit-test-signing-key-32ch!!',
            ],
        ]], $container);

        $guard = $container->getDefinition(PanelAccessGuard::class);
        // Extension sets flags; PanelAccessGuardPass wires TokenStorage at compile time.
        self::assertFalse($guard->getArgument('$allowUnauthenticated'));
        self::assertFalse($guard->getArgument('$roleGateDisabled'));

        (new PanelAccessGuardPass())->process($container);
        self::assertEquals(new Reference('security.token_storage'), $guard->getArgument('$tokenStorage'));

        $export = $container->getDefinition(RoutePathImportExport::class);
        self::assertSame('routing-kit-test-signing-key-32ch!!', $export->getArgument('$signingKey'));

        $audit = $container->getDefinition(RoutePathAuditSubscriber::class);
        self::assertEquals(new Reference('logger'), $audit->getArgument('$logger'));
        self::assertEquals(new Reference('security.token_storage'), $audit->getArgument('$tokenStorage'));
    }

    public function testAllowUnauthenticatedClearsAccessRoles(): void
    {
        $container = $this->createContainer();
        $extension = new RoutingKitExtension();
        $extension->load([[
            'security' => [
                'access_roles'          => ['ROLE_ADMIN'],
                'allow_unauthenticated' => true,
            ],
        ]], $container);

        $guard = $container->getDefinition(PanelAccessGuard::class);
        self::assertTrue($guard->getArgument('$allowUnauthenticated'));
        self::assertFalse($guard->getArgument('$roleGateDisabled'));
        // The panel must show the UNSAFE banner whenever the in-bundle role check is skipped.
        self::assertTrue($container->getDefinition(PanelView::class)->getArgument('$roleGateDisabled'));
        self::assertTrue($container->hasDefinition('nowo.routing_kit.access_checker.allow_all'));
    }

    public function testAllowUnauthenticatedShowsWarningOnRedirectPanel(): void
    {
        $container = $this->createContainer();
        (new RoutingKitExtension())->load([[
            'security'      => ['allow_unauthenticated' => true],
            'url_redirects' => ['enabled' => true],
        ]], $container);

        $controller = $container->getDefinition(UrlRedirectPanelController::class);
        self::assertTrue($container->getDefinition(PanelView::class)->getArgument('$roleGateDisabled'));
        self::assertTrue($container->getDefinition(PanelView::class)->getArgument('$urlRedirectsEnabled'));
        self::assertEquals(new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE), $controller->getArgument('$logger'));
    }

    public function testCanonicalSubscriberCachePool(): void
    {
        $container = $this->createContainer();
        (new RoutingKitExtension())->load([[]], $container);

        $subscriber = $container->getDefinition(CanonicalRedirectSubscriber::class);
        self::assertEquals(new Reference('cache.app', ContainerInterface::NULL_ON_INVALID_REFERENCE), $subscriber->getArgument('$cache'));
        self::assertEquals(new Reference(RouteCacheInvalidator::class, ContainerInterface::NULL_ON_INVALID_REFERENCE), $subscriber->getArgument('$routeTable'));

        $container = $this->createContainer();
        (new RoutingKitExtension())->load([['redirects' => ['canonical_cache_pool' => null]]], $container);
        self::assertNull($container->getDefinition(CanonicalRedirectSubscriber::class)->getArgument('$cache'));
    }

    public function testEmptyAccessRolesKeepsRoleGateEnabled(): void
    {
        $container = $this->createContainer();
        $extension = new RoutingKitExtension();
        $extension->load([[
            'security' => [
                'access_roles'          => [],
                'allow_unauthenticated' => false,
            ],
        ]], $container);

        $guard = $container->getDefinition(PanelAccessGuard::class);
        self::assertFalse($guard->getArgument('$allowUnauthenticated'));
        self::assertFalse($guard->getArgument('$roleGateDisabled'));
        self::assertFalse($container->getDefinition(PanelView::class)->getArgument('$roleGateDisabled'));
    }

    public function testPanelRequiresSecurityBundleWhenAuthenticated(): void
    {
        $container = $this->createContainer();
        $container->setParameter('kernel.bundles', []);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('requires symfony/security-bundle');

        (new RoutingKitExtension())->load([[
            'panel'    => ['enabled' => true],
            'security' => ['allow_unauthenticated' => false],
        ]], $container);
    }

    public function testPanelRequiresSecurityBundleWhenKernelBundlesMissing(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', '/tmp/project');
        $container->setParameter('kernel.cache_dir', '/tmp/cache');
        $container->setParameter('kernel.secret', 'test-secret');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('requires symfony/security-bundle');

        (new RoutingKitExtension())->load([[
            'panel'    => ['enabled' => true],
            'security' => ['allow_unauthenticated' => false],
        ]], $container);
    }

    public function testAcceptsSecurityBundleViaRegisteredExtension(): void
    {
        $container = $this->createContainer();
        $container->setParameter('kernel.bundles', []);
        $container->registerExtension(new class implements ExtensionInterface {
            public function load(array $configs, ContainerBuilder $container): void
            {
            }

            public function getNamespace(): string
            {
                return '';
            }

            public function getXsdValidationBasePath(): false
            {
                return false;
            }

            public function getAlias(): string
            {
                return 'security';
            }
        });
        $container->setDefinition('security.authorization_checker', new Definition());

        (new RoutingKitExtension())->load([[
            'panel'    => ['enabled' => true],
            'security' => ['allow_unauthenticated' => false, 'access_roles' => ['ROLE_ADMIN']],
        ]], $container);

        self::assertTrue($container->hasDefinition('nowo.routing_kit.access_checker.default'));
    }

    public function testCustomAccessCheckerAlias(): void
    {
        $container = $this->createContainer();
        $container->setDefinition('app.routing_access', new Definition(AllowAllRoutingKitAccessChecker::class));

        (new RoutingKitExtension())->load([[
            'security' => [
                'allow_unauthenticated' => false,
                'access_checker'        => 'app.routing_access',
            ],
        ]], $container);

        self::assertSame(
            'app.routing_access',
            (string) $container->getAlias(RoutingKitAccessCheckerInterface::class),
        );
    }

    public function testLoadRemovesPanelControllerWhenPanelIsDisabled(): void
    {
        $container = $this->createContainer();
        $extension = new RoutingKitExtension();

        $extension->load([[
            'panel' => ['enabled' => false],
        ]], $container);

        self::assertFalse($container->hasDefinition(RoutingPanelController::class));
        self::assertFalse($container->hasDefinition(UrlRedirectPanelController::class));
    }

    public function testUrlRedirectsAreOptIn(): void
    {
        $container = $this->createContainer();
        (new RoutingKitExtension())->load([[]], $container);

        self::assertFalse($container->getParameter('nowo.routing_kit.url_redirects.enabled'));
        self::assertTrue($container->hasDefinition(UrlRedirectPanelController::class), 'Kept so its routes answer 404, not 500.');
        self::assertFalse($container->hasAlias(UrlRedirectStorageInterface::class));
        foreach ([FilesystemUrlRedirectStorage::class, UrlRedirectMatcher::class, UrlRedirectSubscriber::class, UrlRedirectValidator::class,
            ProtectedPaths::class, LivePublicPaths::class, RecordRedirectHitHandler::class] as $id) {
            self::assertFalse($container->hasDefinition($id), $id);
        }
        self::assertFalse($container->getDefinition(RoutingKitTwigExtension::class)->getArgument('$urlRedirectsEnabled'));
    }

    public function testUrlRedirectsEnabledWithFilesystemDefaults(): void
    {
        $container = $this->createContainer();
        (new RoutingKitExtension())->load([[
            'panel'         => ['path_prefix' => '/_admin/routing', 'list_page_size' => 20],
            'url_redirects' => ['enabled' => true, 'file' => '/tmp/r.json', 'protected_prefixes' => ['/admin', '/admin']],
        ]], $container);

        self::assertSame(FilesystemUrlRedirectStorage::class, (string) $container->getAlias(UrlRedirectStorageInterface::class));
        self::assertSame('/tmp/r.json', $container->getDefinition(FilesystemUrlRedirectStorage::class)->getArgument('$filePath'));
        self::assertTrue($container->hasDefinition(UrlRedirectSubscriber::class));
        self::assertTrue($container->hasDefinition(UrlRedirectValidator::class));

        $protected = $container->getDefinition(ProtectedPaths::class);
        self::assertSame(['/admin', '/_admin/routing'], $protected->getArgument('$prefixes'));
        self::assertSame(ProtectedPaths::DEFAULT_STARTS, $protected->getArgument('$starts'));

        $live = $container->getDefinition(LivePublicPaths::class);
        self::assertSame('router', (string) $live->getArgument('$router'));
        $checkers = $live->getArgument('$checkers');
        self::assertInstanceOf(TaggedIteratorArgument::class, $checkers);
        self::assertSame(LivePathCheckerInterface::TAG, $checkers->getTag());
        self::assertArrayHasKey(LivePathCheckerInterface::class, $container->getAutoconfiguredInstanceof());

        $matcher = $container->getDefinition(UrlRedirectMatcher::class);
        self::assertSame('cache.app', (string) $matcher->getArgument('$cache'));
        self::assertNull($matcher->getArgument('$bus'));
        self::assertSame(3600, $matcher->getArgument('$cacheTtl'));
        self::assertTrue($matcher->getArgument('$trackHits'));
        self::assertFalse($container->hasDefinition(RecordRedirectHitHandler::class), 'No bus: synchronous hits, no handler.');

        $controller = $container->getDefinition(UrlRedirectPanelController::class);
        self::assertSame('/_admin/routing', $container->getDefinition(PanelView::class)->getArgument('$pathPrefix'));
        self::assertSame(20, $controller->getArgument('$listPageSize'));
        self::assertTrue($container->getDefinition(RoutingKitTwigExtension::class)->getArgument('$urlRedirectsEnabled'));
    }

    public function testUrlRedirectsWithCustomStorageBusAndNoCache(): void
    {
        $container = $this->createContainer();
        (new RoutingKitExtension())->load([[
            'url_redirects' => [
                'enabled'    => true,
                'storage'    => 'app.redirect_storage',
                'cache_pool' => null,
                'hits'       => ['message_bus' => 'messenger.default_bus'],
            ],
        ]], $container);

        self::assertSame('app.redirect_storage', (string) $container->getAlias(UrlRedirectStorageInterface::class));
        $matcher = $container->getDefinition(UrlRedirectMatcher::class);
        self::assertNull($matcher->getArgument('$cache'));
        self::assertSame('messenger.default_bus', (string) $matcher->getArgument('$bus'));
        self::assertTrue($container->hasDefinition(RecordRedirectHitHandler::class));
        self::assertNotEmpty((new ReflectionClass(RecordRedirectHitHandler::class))->getAttributes(AsMessageHandler::class));
    }

    public function testUrlRedirectsHitsDisabledDropsHandler(): void
    {
        $container = $this->createContainer();
        (new RoutingKitExtension())->load([[
            'url_redirects' => ['enabled' => true, 'hits' => ['enabled' => false, 'message_bus' => 'messenger.default_bus']],
        ]], $container);

        self::assertFalse($container->hasDefinition(RecordRedirectHitHandler::class));
        self::assertFalse($container->getDefinition(UrlRedirectMatcher::class)->getArgument('$trackHits'));
    }

    public function testUrlRedirectsWithPanelDisabledKeepsListenerOnly(): void
    {
        $container = $this->createContainer();
        (new RoutingKitExtension())->load([[
            'panel'         => ['enabled' => false],
            'url_redirects' => ['enabled' => true],
        ]], $container);

        self::assertTrue($container->hasDefinition(UrlRedirectSubscriber::class));
        self::assertFalse($container->hasDefinition(UrlRedirectPanelController::class));
    }

    public function testLoadDisablesBundleWhenEnabledFalse(): void
    {
        $container = $this->createContainer();
        $extension = new RoutingKitExtension();

        $extension->load([['enabled' => false, 'url_redirects' => ['enabled' => true]]], $container);

        self::assertFalse($container->hasDefinition(RoutingPanelController::class));
        self::assertFalse($container->hasDefinition(UrlRedirectPanelController::class));
        self::assertFalse($container->hasDefinition(UrlRedirectSubscriber::class));
        self::assertFalse($container->hasDefinition(DbRouteLoader::class));
        self::assertFalse($container->hasDefinition(RouteTableFreshnessSubscriber::class));
        self::assertFalse($container->hasDefinition(CanonicalRedirectSubscriber::class));
        self::assertFalse($container->hasDefinition(RootRedirectSubscriber::class));
    }

    public function testPrependRegistersNamedAssetPackageWhenFrameworkIsPresent(): void
    {
        $container = $this->createContainer();
        $container->registerExtension(new class implements ExtensionInterface {
            public function load(array $configs, ContainerBuilder $container): void
            {
            }

            public function getNamespace(): string
            {
                return '';
            }

            public function getXsdValidationBasePath(): false
            {
                return false;
            }

            public function getAlias(): string
            {
                return 'framework';
            }
        });

        (new RoutingKitExtension())->prepend($container);

        $prepended = $container->getExtensionConfig('framework');
        self::assertNotSame([], $prepended);
        self::assertSame(
            '/bundles/noworoutingkit',
            $prepended[0]['assets']['packages'][Configuration::ALIAS]['base_path'] ?? null,
        );
    }

    public function testPrependIsNoopWithoutFrameworkExtension(): void
    {
        $container = $this->createContainer();
        (new RoutingKitExtension())->prepend($container);

        self::assertSame([], $container->getExtensionConfig('framework'));
    }

    public function testPrependSeedsFormKitRoutingKitProfileWhenHostUnset(): void
    {
        $container = $this->createContainer();
        $this->registerStubExtension($container, 'nowo_form_kit');
        $this->registerStubExtension($container, 'framework');

        (new RoutingKitExtension())->prepend($container);

        $found = false;
        foreach ($container->getExtensionConfig('nowo_form_kit') as $cfg) {
            if (($cfg['css_framework'] ?? null) === 'bootstrap'
                && isset($cfg['profiles']['routing_kit']['alias'])
                && $cfg['profiles']['routing_kit']['alias'] === 'routing_kit'
            ) {
                $found = true;
                self::assertSame(NowoRoutingKitBundle::TRANSLATION_DOMAIN, $cfg['profiles']['routing_kit']['translation_domain']);
                self::assertFalse($cfg['profiles']['routing_kit']['auto_placeholder']);
                self::assertFalse($cfg['profiles']['routing_kit']['auto_help']);
                self::assertSame('nowo-ui-input form-control', $cfg['profiles']['routing_kit']['defaults']['attr']['class']);
                break;
            }
        }
        self::assertTrue($found, 'Expected nowo_form_kit routing_kit profile and css_framework bootstrap.');
    }

    public function testPrependDoesNotOverrideExplicitFormKitHostConfig(): void
    {
        $container = $this->createContainer();
        $this->registerStubExtension($container, 'nowo_form_kit');
        $container->prependExtensionConfig('nowo_form_kit', [
            'css_framework' => 'none',
            'profiles'      => [
                'routing_kit' => [
                    'alias'              => 'routing_kit',
                    'translation_domain' => 'HostDomain',
                ],
            ],
        ]);
        $this->registerStubExtension($container, 'framework');

        (new RoutingKitExtension())->prepend($container);

        $bootstrapSeed    = false;
        $routingKitReseed = false;
        foreach ($container->getExtensionConfig('nowo_form_kit') as $cfg) {
            if (($cfg['css_framework'] ?? null) === 'bootstrap') {
                $bootstrapSeed = true;
            }
            if (isset($cfg['profiles']['routing_kit']['translation_domain'])
                && $cfg['profiles']['routing_kit']['translation_domain'] === NowoRoutingKitBundle::TRANSLATION_DOMAIN
            ) {
                $routingKitReseed = true;
            }
        }
        self::assertFalse($bootstrapSeed, 'Must not prepend FormKit css_framework when host already set it.');
        self::assertFalse($routingKitReseed, 'Must not re-seed routing_kit profile when host already defined it.');
    }

    public function testPrependSkipsFormKitWhenExtensionMissing(): void
    {
        $container = $this->createContainer();
        $this->registerStubExtension($container, 'framework');

        (new RoutingKitExtension())->prepend($container);

        self::assertSame([], $container->getExtensionConfig('nowo_form_kit'));
    }

    public function testPrependSeedsUiKitFromWebUiWhenHostUnset(): void
    {
        $container = $this->createContainer();
        $this->registerStubExtension($container, 'nowo_ui_kit');
        $this->registerStubExtension($container, 'framework');
        $container->prependExtensionConfig(Configuration::ALIAS, [
            'web_ui' => [
                'css_framework' => 'bootstrap',
                'icon_set'      => 'bootstrap-icons',
            ],
        ]);

        (new RoutingKitExtension())->prepend($container);

        $found = false;
        foreach ($container->getExtensionConfig('nowo_ui_kit') as $cfg) {
            if (($cfg['css_framework'] ?? null) === 'bootstrap5'
                && ($cfg['icon_set'] ?? null) === 'bootstrap-icons'
            ) {
                $found = true;
                break;
            }
        }
        self::assertTrue($found, 'Expected nowo_ui_kit defaults seeded from web_ui (bootstrap → bootstrap5).');
    }

    public function testPrependDoesNotOverrideExplicitUiKitHostConfig(): void
    {
        $container = $this->createContainer();
        $this->registerStubExtension($container, 'nowo_ui_kit');
        $container->prependExtensionConfig('nowo_ui_kit', [
            'css_framework' => 'bootstrap5',
            'icon_set'      => 'none',
        ]);
        $this->registerStubExtension($container, 'framework');
        $container->prependExtensionConfig(Configuration::ALIAS, [
            'web_ui' => [
                'css_framework' => 'custom',
                'icon_set'      => 'bootstrap-icons',
            ],
        ]);

        (new RoutingKitExtension())->prepend($container);

        $reseeds = 0;
        foreach ($container->getExtensionConfig('nowo_ui_kit') as $cfg) {
            if (($cfg['css_framework'] ?? null) === 'custom' || ($cfg['icon_set'] ?? null) === 'bootstrap-icons') {
                ++$reseeds;
            }
        }
        self::assertSame(0, $reseeds, 'Must not re-seed UiKit when host already set css_framework and icon_set.');
    }

    public function testPrependIgnoresNonArrayUiKitAndFormKitConfigs(): void
    {
        $container = $this->createContainer();
        $this->registerStubExtension($container, 'nowo_ui_kit');
        $this->registerStubExtension($container, 'nowo_form_kit');
        $this->registerStubExtension($container, 'framework');

        $container->prependExtensionConfig(Configuration::ALIAS, ['web_ui' => ['css_framework' => 'tailwind']]);
        // Inject non-array config bags (prependExtensionConfig is typed as array).
        $ref                        = new ReflectionProperty(ContainerBuilder::class, 'extensionConfigs');
        $configs                    = $ref->getValue($container);
        $configs['nowo_ui_kit'][]   = 'invalid';
        $configs['nowo_form_kit'][] = 'invalid';
        $ref->setValue($container, $configs);

        (new RoutingKitExtension())->prepend($container);

        $uiSeeded = false;
        foreach ($container->getExtensionConfig('nowo_ui_kit') as $cfg) {
            if (is_array($cfg) && array_key_exists('css_framework', $cfg)) {
                $uiSeeded = true;
            }
        }
        self::assertTrue($uiSeeded);

        $formSeeded = false;
        foreach ($container->getExtensionConfig('nowo_form_kit') as $cfg) {
            if (is_array($cfg) && (($cfg['css_framework'] ?? null) === 'bootstrap')) {
                $formSeeded = true;
            }
        }
        self::assertTrue($formSeeded);
    }

    public function testPrependBridgesTheDeprecatedChromeMapsIntoTheUiKitTheme(): void
    {
        $container = $this->createContainer();
        $this->registerStubExtension($container, 'nowo_ui_kit');
        $container->prependExtensionConfig(Configuration::ALIAS, ['web_ui' => [
            'classes'  => ['btn_primary' => 'btn btn-moss', 'action_delete' => 'text-red-700'],
            'partials' => ['pagination' => 'kit/_pagination.html.twig', 'action_inner' => 'x.html.twig'],
        ]]);

        $this->expectUserDeprecationMessageMatches('/"nowo_routing_kit\.web_ui\.classes" option is deprecated, use "nowo_ui_kit\.theme\.bundles\.NowoRoutingKitBundle\.classes"/');
        $this->expectUserDeprecationMessageMatches('/"nowo_routing_kit\.web_ui\.partials" option is deprecated/');

        (new RoutingKitExtension())->prepend($container);
        self::assertSame([[
            'theme' => ['bundles' => ['NowoRoutingKitBundle' => [
                'classes'  => ['btn_primary' => ['value' => 'btn btn-moss', 'framework_defaults' => false], 'action_danger' => 'text-red-700'],
                'partials' => ['pagination' => 'kit/_pagination.html.twig'],
            ]]],
        ]], $container->getExtensionConfig('nowo_ui_kit'));
    }

    public function testPrependDoesNotSeedUiKitWithoutDeprecatedKeys(): void
    {
        $container = $this->createContainer();
        $this->registerStubExtension($container, 'nowo_ui_kit');

        (new RoutingKitExtension())->prepend($container);

        self::assertSame([], $container->getExtensionConfig('nowo_ui_kit'), 'css_framework / icon_set are inherited from nowo_ui_kit.');
    }

    public function testWebUiDisabledRemovesThePanel(): void
    {
        $container = $this->createContainer();
        (new RoutingKitExtension())->load([['web_ui' => ['enabled' => false, 'layout_template' => 'admin.html.twig'], 'security' => ['access_roles' => []]]], $container);

        self::assertFalse($container->hasDefinition(PanelView::class));
        self::assertFalse($container->hasDefinition(RoutingPanelController::class));
        self::assertFalse($container->getParameter('nowo.routing_kit.panel.enabled'));
        self::assertNull($container->getParameter('nowo.routing_kit.panel.role'));
    }

    public function testPanelViewReceivesTheWebUiSettings(): void
    {
        $container = $this->createContainer();
        (new RoutingKitExtension())->load([[
            'security' => ['access_roles' => ['ROLE_ROUTES']],
            'web_ui'   => [
                'path_prefix'         => '/admin/routing',
                'layout_template'     => 'admin/layout.html.twig',
                'templates'           => ['index' => 'admin/routes.html.twig'],
                'import_display'      => 'modal',
                'show_row_count'      => false,
                'primary_action_last' => true,
                'header_actions'      => 'page_actions',
            ],
        ]], $container);

        $view = $container->getDefinition(PanelView::class);
        self::assertSame('/admin/routing', $view->getArgument('$pathPrefix'));
        self::assertSame('admin/layout.html.twig', $view->getArgument('$layoutTemplate'));
        self::assertSame(['index' => 'admin/routes.html.twig'], $view->getArgument('$templates'));
        self::assertSame('modal', $view->getArgument('$importDisplay'));
        self::assertFalse($view->getArgument('$showRowCount'));
        self::assertTrue($view->getArgument('$primaryActionLast'));
        self::assertSame('page_actions', $view->getArgument('$headerActions'));
        self::assertFalse($view->getArgument('$urlRedirectsEnabled'));
        self::assertSame('/admin/routing', $container->getParameter('nowo.routing_kit.web_ui.path_prefix'));
        self::assertSame('ROLE_ROUTES', $container->getParameter('nowo.routing_kit.panel.role'));
    }

    private function registerStubExtension(ContainerBuilder $container, string $alias): void
    {
        $container->registerExtension(new class($alias) implements ExtensionInterface {
            public function __construct(private readonly string $extensionAlias)
            {
            }

            public function load(array $configs, ContainerBuilder $container): void
            {
            }

            public function getNamespace(): string
            {
                return '';
            }

            public function getXsdValidationBasePath(): false
            {
                return false;
            }

            public function getAlias(): string
            {
                return $this->extensionAlias;
            }
        });
    }

    public function testFilesystemBackendIsTheDefault(): void
    {
        $container = $this->createContainer();
        (new RoutingKitExtension())->load([['url_redirects' => ['enabled' => true]]], $container);

        self::assertSame(FilesystemRoutePathStorage::class, (string) $container->getAlias(RoutePathStorageInterface::class));
        self::assertSame(RequestScopedVersionMarker::class, (string) $container->getAlias(SharedVersionMarkerInterface::class));
        self::assertSame(FilesystemVersionMarker::class, (string) $container->getDefinition(RequestScopedVersionMarker::class)->getArgument(0));
        self::assertSame(['%kernel.cache_dir%'], $container->getDefinition(FilesystemVersionMarker::class)->getArguments());
        self::assertNull($container->getDefinition(UrlRedirectMatcher::class)->getArgument('$versionMarker'), 'The per-host file keeps the 1.20 redirect cache key.');
        self::assertFalse($container->hasDefinition(DoctrineRoutePathStorage::class));
        self::assertFalse($container->hasDefinition(RoutingKitSchema::class));

        // The copy commands exist before the switch (copy first, then switch), with the database marker.
        $copy = $container->getDefinition(CopyStorageToDatabaseCommand::class);
        self::assertSame([['connection' => 'doctrine.dbal.default_connection']], $copy->getTag(CopyCommandsPass::TAG));
        $marker = $copy->getArgument(6);
        self::assertInstanceOf(Definition::class, $marker);
        self::assertSame(DoctrineVersionMarker::class, $marker->getClass());
        self::assertTrue($container->hasDefinition(CopyStorageToFilesystemCommand::class));

        // A host without that DBAL connection gets neither command.
        (new CopyCommandsPass())->process($container);
        self::assertFalse($container->hasDefinition(CopyStorageToDatabaseCommand::class));
        self::assertFalse($container->hasDefinition(CopyStorageToFilesystemCommand::class));
    }

    public function testCopyCommandsStayWhenTheConnectionExists(): void
    {
        $container = $this->createContainer();
        $container->setDefinition('doctrine.dbal.default_connection', new Definition(stdClass::class));
        (new RoutingKitExtension())->load([[]], $container);

        (new CopyCommandsPass())->process($container);

        self::assertTrue($container->hasDefinition(CopyStorageToDatabaseCommand::class));
        self::assertTrue($container->hasDefinition(CopyStorageToFilesystemCommand::class));
    }

    public function testDoctrineBackendWiresTheDatabaseStoragesMarkerListenerAndCommand(): void
    {
        $container = $this->createContainer();
        (new RoutingKitExtension())->load([[
            'storage'       => ['backend' => 'doctrine', 'doctrine' => ['connection' => 'routing', 'table_prefix' => 'app_'], 'lock_timeout' => 2.5],
            'url_redirects' => ['enabled' => true],
        ]], $container);

        self::assertSame(DoctrineRoutePathStorage::class, (string) $container->getAlias(RoutePathStorageInterface::class));
        self::assertSame(DoctrineUrlRedirectStorage::class, (string) $container->getAlias(UrlRedirectStorageInterface::class));
        self::assertSame(RequestScopedVersionMarker::class, (string) $container->getAlias(SharedVersionMarkerInterface::class));
        self::assertSame(DoctrineVersionMarker::class, (string) $container->getDefinition(RequestScopedVersionMarker::class)->getArgument(0));
        self::assertSame('doctrine.dbal.routing_connection', (string) $container->getDefinition(DoctrineRoutePathStorage::class)->getArgument(0));
        self::assertSame(['app_'], $container->getDefinition(RoutingKitSchema::class)->getArguments());
        self::assertSame([['event' => 'postGenerateSchema', 'connection' => 'routing']], $container->getDefinition(RoutingKitSchemaListener::class)->getTag('doctrine.event_listener'));
        self::assertTrue($container->getDefinition(CopyStorageToDatabaseCommand::class)->hasTag('console.command'));
        self::assertSame(SharedVersionMarkerInterface::class, (string) $container->getDefinition(UrlRedirectMatcher::class)->getArgument('$versionMarker'));
        $invalidator = $container->getDefinition(RouteCacheInvalidator::class);
        self::assertSame(SharedVersionMarkerInterface::class, (string) $invalidator->getArgument('$versionMarker'));
        self::assertSame(2.5, $invalidator->getArgument('$lockTimeout'));
    }

    public function testHostStorageServicesStillWinOverTheBackend(): void
    {
        $container = $this->createContainer();
        (new RoutingKitExtension())->load([[
            'storage'       => ['backend' => 'doctrine', 'path_storage' => 'app.paths'],
            'url_redirects' => ['enabled' => true, 'storage' => 'app.redirects'],
        ]], $container);

        self::assertSame('app.paths', (string) $container->getAlias(RoutePathStorageInterface::class));
        self::assertSame('app.redirects', (string) $container->getAlias(UrlRedirectStorageInterface::class));
    }

    public function testCachePoolMarker(): void
    {
        $container = $this->createContainer();
        (new RoutingKitExtension())->load([['storage' => ['version_marker' => ['adapter' => 'cache', 'cache_pool' => 'cache.redis']]]], $container);

        self::assertSame(RequestScopedVersionMarker::class, (string) $container->getAlias(SharedVersionMarkerInterface::class));
        self::assertSame(CacheVersionMarker::class, (string) $container->getDefinition(RequestScopedVersionMarker::class)->getArgument(0));
        self::assertSame('cache.redis', (string) $container->getDefinition(CacheVersionMarker::class)->getArgument(0));
        self::assertSame(FilesystemRoutePathStorage::class, (string) $container->getAlias(RoutePathStorageInterface::class));
    }

    public function testDoctrineMarkerWithFileStorage(): void
    {
        $container = $this->createContainer();
        (new RoutingKitExtension())->load([['storage' => ['version_marker' => ['adapter' => 'doctrine']]]], $container);

        self::assertSame(RequestScopedVersionMarker::class, (string) $container->getAlias(SharedVersionMarkerInterface::class));
        self::assertSame(DoctrineVersionMarker::class, (string) $container->getDefinition(RequestScopedVersionMarker::class)->getArgument(0));
        self::assertTrue($container->hasDefinition(RoutingKitSchema::class));
        self::assertTrue($container->hasDefinition(CopyStorageToDatabaseCommand::class));
    }

    public function testCacheMarkerNeedsAPool(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('storage.version_marker.cache_pool is required');
        (new RoutingKitExtension())->load([['storage' => ['version_marker' => ['adapter' => 'cache']]]], $this->createContainer());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidTablePrefixes(): iterable
    {
        yield 'sql' => ['x; DROP'];
        yield 'leading digit' => ['1app_'];
        yield '25 characters' => [str_repeat('a', 25)];
    }

    #[DataProvider('invalidTablePrefixes')]
    public function testTablePrefixIsValidated(string $prefix): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('at most 24 characters');
        (new RoutingKitExtension())->load([['storage' => ['doctrine' => ['table_prefix' => $prefix]]]], $this->createContainer());
    }

    public function testTablePrefixOfTwentyFourCharactersIsAccepted(): void
    {
        $container = $this->createContainer();
        (new RoutingKitExtension())->load([['storage' => ['backend' => 'doctrine', 'doctrine' => ['table_prefix' => '_' . str_repeat('a', 23)]]]], $container);

        self::assertSame(['_' . str_repeat('a', 23)], $container->getDefinition(RoutingKitSchema::class)->getArguments());
    }

    private function createContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', '/tmp/project');
        $container->setParameter('kernel.cache_dir', '/tmp/cache');
        $container->setParameter('kernel.secret', 'test-secret');
        $container->setParameter('kernel.bundles', ['SecurityBundle' => 'Symfony\\Bundle\\SecurityBundle\\SecurityBundle']);

        return $container;
    }
}
