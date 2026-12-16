<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle;

use Nowo\RoutingKitBundle\DependencyInjection\Compiler\CopyCommandsPass;
use Nowo\RoutingKitBundle\DependencyInjection\Compiler\CsrfProtectionPass;
use Nowo\RoutingKitBundle\DependencyInjection\Compiler\PanelAccessGuardPass;
use Nowo\RoutingKitBundle\DependencyInjection\Compiler\SeoKitBridgePass;
use Nowo\RoutingKitBundle\DependencyInjection\Compiler\TwigPathsPass;
use Nowo\RoutingKitBundle\DependencyInjection\RoutingKitExtension;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\HttpKernel\Bundle\Bundle;

final class NowoRoutingKitBundle extends Bundle
{
    public const TRANSLATION_DOMAIN = 'NowoRoutingKitBundle';

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new TwigPathsPass());
        $container->addCompilerPass(new SeoKitBridgePass());
        $container->addCompilerPass(new PanelAccessGuardPass());
        $container->addCompilerPass(new CsrfProtectionPass());
        $container->addCompilerPass(new CopyCommandsPass());
    }

    public function getContainerExtension(): ?ExtensionInterface
    {
        if ($this->extension === null) {
            // @igor-ignore - Boot-time Symfony Bundle extension cache (not request state).
            $this->extension = new RoutingKitExtension();
        }

        return $this->extension instanceof ExtensionInterface ? $this->extension : null;
    }
}
