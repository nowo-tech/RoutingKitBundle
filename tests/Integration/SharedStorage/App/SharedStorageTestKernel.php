<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Integration\SharedStorage\App;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Nowo\FormKitBundle\NowoFormKitBundle;
use Nowo\RoutingKitBundle\NowoRoutingKitBundle;
use Nowo\UiKitBundle\NowoUiKitBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;

/**
 * One "pod" of a multi-host install: its own cache directory (compiled routes, cache.app pool) and the shared
 * database (Doctrine backend + Doctrine version marker). Two instances in one process stand for two pods.
 */
final class SharedStorageTestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $connectionParams DBAL parameters of the shared database
     * @param string $pod letters only: keeps the two compiled containers apart in one process
     * @param array<string, mixed> $routingKit extra nowo_routing_kit config
     */
    public function __construct(
        private readonly string $baseDir,
        private readonly array $connectionParams,
        private readonly string $pod,
        private readonly array $routingKit = [],
    ) {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new TwigExtraBundle();
        yield new NowoUiKitBundle();
        yield new NowoFormKitBundle();
        yield new NowoRoutingKitBundle();
    }

    public function getProjectDir(): string
    {
        return $this->baseDir;
    }

    public function getCacheDir(): string
    {
        return $this->baseDir . '/cache';
    }

    public function getLogDir(): string
    {
        return $this->baseDir . '/log';
    }

    protected function getContainerClass(): string
    {
        return parent::getContainerClass() . $this->pod;
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret'                => 'integration-secret',
            'test'                  => true,
            'http_method_override'  => false,
            'handle_all_throwables' => true,
            'php_errors'            => ['log' => true],
            'session'               => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'csrf_protection'       => true,
            'form'                  => ['csrf_protection' => true],
            'default_locale'        => 'en',
        ]);
        $container->extension('nowo_routing_kit', $this->routingKit + [
            'default_locale' => 'en',
            'locales'        => ['en'],
            'storage'        => ['backend' => 'doctrine'],
            'discovery'      => ['scan_dirs' => [__DIR__]],
            'security'       => ['access_roles' => [], 'allow_unauthenticated' => true],
            'url_redirects'  => ['enabled' => true],
        ]);

        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set(SharedPageController::class)->public()->tag('controller.service_arguments');
        $services->set('logger', NullLogger::class);
        $services->set('doctrine.dbal.default_connection', Connection::class)
            ->factory([DriverManager::class, 'getConnection'])
            ->args([$this->connectionParams])
            ->public();
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('@NowoRoutingKitBundle/Resources/config/routes.yaml');
        $routes->import('.', 'nowo_routing_kit');
    }
}
