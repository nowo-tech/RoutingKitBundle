<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Tests\Integration\Switches;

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
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;

use function sys_get_temp_dir;

/**
 * Application kernel with debug off, configured by an array or by a YAML file with `when@<env>` blocks: every compiler
 * pass runs and the container is dumped, as in an application.
 */
final class SwitchesKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(private readonly array $config, private readonly ?string $file, string $environment, private readonly bool $uiKit = true)
    {
        parent::__construct($environment, false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new TwigExtraBundle();
        yield new SecurityBundle();
        yield new NowoFormKitBundle();
        if ($this->uiKit) {
            yield new NowoUiKitBundle();
        }
        yield new NowoRoutingKitBundle();
    }

    public function getProjectDir(): string
    {
        return self::root();
    }

    public function getCacheDir(): string
    {
        return self::root() . '/cache';
    }

    public function getLogDir(): string
    {
        return self::root() . '/log';
    }

    public static function root(): string
    {
        return sys_get_temp_dir() . '/nowo-routing-kit-switches';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret'                => 'switches-test',
            'test'                  => true,
            'http_method_override'  => false,
            'handle_all_throwables' => true,
            'router'                => ['utf8' => true],
            'session'               => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'form'                  => ['enabled' => true],
            'csrf_protection'       => ['enabled' => true],
            'php_errors'            => ['log' => true],
        ]);
        $container->extension('nowo_routing_kit', $this->config);
        if ($this->file !== null) {
            $container->import(__DIR__ . '/config/' . $this->file . '.yaml');
        }
        $container->services()->set('logger', NullLogger::class);
        $container->services()->set(AuthorizationCheckerInterface::class, DenyAllAuthorizationChecker::class);
        $container->services()->alias('security.authorization_checker', AuthorizationCheckerInterface::class);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
    }
}
