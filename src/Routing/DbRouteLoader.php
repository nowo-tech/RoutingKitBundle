<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Routing;

use Nowo\RoutingKitBundle\Discovery\RoutableControllerDiscovery;
use Nowo\RoutingKitBundle\Locale\LocaleProviderInterface;
use Nowo\RoutingKitBundle\Model\RoutePathDefinition;
use Nowo\RoutingKitBundle\Storage\RoutePathStorageInterface;
use RuntimeException;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

use function implode;
use function is_array;
use function is_string;
use function preg_quote;
use function sprintf;

/**
 * Loads DB/filesystem path definitions as Symfony routes (overwrites same names when imported last).
 *
 * Registers one route per locale as `{name}.{locale}` with `_canonical_route` set so
 * `UrlGenerator::generate('name', ['_locale' => 'en'])` and Twig `path()` work.
 *
 * Default locale uses the unprefixed path when {@see $registerUnprefixedDefault} is true;
 * other locales use `/{locale}{path}`.
 *
 * Stored `controller` overrides are applied only when {@see $allowControllerOverride} is true.
 *
 * The duplicate-import guard is cleared by {@see reset()}, which {@see RouteCacheInvalidator} calls
 * before the router rebuilds its collection in a long-running worker.
 */
final class DbRouteLoader extends Loader implements ResetInterface
{
    private bool $loaded = false;

    public function __construct(
        private readonly RoutePathStorageInterface $storage,
        private readonly LocaleProviderInterface $locales,
        private readonly PublicPathResolverInterface $pathResolver,
        private readonly RoutableControllerDiscovery $discovery,
        private readonly bool $registerUnprefixedDefault = true,
        private readonly bool $allowControllerOverride = false,
        ?string $env = null,
    ) {
        parent::__construct($env);
    }

    public function reset(): void
    {
        $this->loaded = false;
    }

    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        if ($this->loaded) {
            throw new RuntimeException('Do not add the RoutingKit loader twice.');
        }
        $this->loaded = true;

        try {
            return $this->buildCollection();
        } catch (Throwable $failure) {
            // A failed load (database down…) must not block the next one: a kept-alive worker retries on its next request.
            $this->loaded = false;

            throw $failure;
        }
    }

    private function buildCollection(): RouteCollection
    {
        $collection    = new RouteCollection();
        $defaultLocale = $this->locales->getDefaultLocale();

        $all     = $this->storage->all();
        $index   = PublicPathResolver::indexDefinitions($all);
        $byRoute = [];
        foreach ($all as $definition) {
            if (!$definition->enabled) {
                continue;
            }
            $byRoute[$definition->routeName][$definition->locale] = $definition;
        }

        foreach ($byRoute as $routeName => $localeMap) {
            /** @var array<string, RoutePathDefinition> $localeMap */
            $discovered = $this->discovery->findByRouteName($routeName) ?? [];
            $controller = null;
            if (is_string($discovered['controller'] ?? null)) {
                $controller = $discovered['controller'];
            }

            $requirements = $this->buildRequirements($routeName);

            foreach ($this->locales->getLocales() as $locale) {
                $definition = $localeMap[$locale]
                    ?? (isset($localeMap[$defaultLocale])
                        ? $this->pathResolver->resolveDefinition($routeName, $locale, $index)
                        : null);

                if ($definition === null) {
                    continue;
                }

                if (!SafePublicPath::isSafeStoredPath($definition->path)) {
                    continue;
                }

                $resolvedController = $controller;
                if ($this->allowControllerOverride
                    && $definition->controller !== null
                    && $definition->controller !== ''
                    && $this->isAllowedControllerOverride($routeName, $definition->controller)
                ) {
                    $resolvedController = $definition->controller;
                }
                if ($resolvedController === null) {
                    continue;
                }

                $path = ($locale === $defaultLocale && $this->registerUnprefixedDefault)
                    ? $this->pathResolver->unprefixedPath($definition)
                    : $this->pathResolver->prefixedPath($definition);

                if (!SafePublicPath::isSafeStoredPath($path)) {
                    continue;
                }

                $collection->add(
                    sprintf('%s.%s', $routeName, $locale),
                    new Route(
                        path: $path,
                        defaults: [
                            '_controller'      => $resolvedController,
                            '_locale'          => $locale,
                            '_canonical_route' => $routeName,
                        ],
                        requirements: $requirements,
                    ),
                );
            }
        }

        return $collection;
    }

    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === 'nowo_routing_kit';
    }

    private function isAllowedControllerOverride(string $routeName, string $controller): bool
    {
        $discovered = $this->discovery->findByRouteName($routeName);
        if ($discovered === null) {
            return false;
        }

        $allowed = $discovered['controller'] ?? null;

        return is_string($allowed) && $allowed !== '' && $allowed === $controller;
    }

    /**
     * @return array<string, string>
     */
    private function buildRequirements(string $routeName): array
    {
        $discovered = $this->discovery->findByRouteName($routeName) ?? [];
        $params     = $discovered['params'] ?? [];
        if ($params === []) {
            return [];
        }

        $requirements = [];
        foreach ($params as $param) {
            $name = $param['name'] ?? null;
            if (!is_string($name)) {
                continue; // @codeCoverageIgnore
            }
            if ($name === '') {
                continue; // @codeCoverageIgnore
            }
            if (isset($param['requirement']) && is_string($param['requirement']) && $param['requirement'] !== '') {
                $requirements[$name] = $param['requirement'];
            } elseif (isset($param['enum']) && is_array($param['enum']) && $param['enum'] !== []) {
                $quoted = [];
                foreach ($param['enum'] as $value) {
                    if (is_string($value)) {
                        $quoted[] = preg_quote($value, '#');
                    }
                }
                $requirements[$name] = implode('|', $quoted);
            }
        }

        return $requirements;
    }
}
