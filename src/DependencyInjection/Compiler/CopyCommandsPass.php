<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function is_string;

/**
 * The storage copy commands (since 1.21.0) are registered with every backend, so the copy to the database can run
 * before `storage.backend` is switched. A host without the configured DBAL connection (no DoctrineBundle) gets
 * neither command instead of a broken container.
 */
final class CopyCommandsPass implements CompilerPassInterface
{
    public const TAG = 'nowo_routing_kit.storage_copy_command';

    public function process(ContainerBuilder $container): void
    {
        foreach ($container->findTaggedServiceIds(self::TAG) as $id => $tags) {
            $connection = $tags[0]['connection'] ?? null;
            if (!is_string($connection) || !$container->has($connection)) {
                $container->removeDefinition($id);
            }
        }
    }
}
