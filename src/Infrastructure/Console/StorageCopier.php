<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Infrastructure\Console;

use Nowo\RoutingKitBundle\Model\RoutePathDefinition;
use Nowo\RoutingKitBundle\Model\UrlRedirect;
use Nowo\RoutingKitBundle\Storage\RoutePathStorageInterface;
use Nowo\RoutingKitBundle\Storage\UrlRedirectStorageInterface;

use function count;

/**
 * Row copy of the two storage commands (since 1.21.0). A row whose id, (route, locale) or source path is already in the
 * target is left as it is, so a second run copies nothing. Rows keep their ids; redirect hit counts are copied; the
 * optimistic version restarts in the target. Stateless.
 *
 * @internal
 */
final class StorageCopier
{
    /**
     * @return array{int, int} copied, already present
     */
    public static function copyPaths(RoutePathStorageInterface $source, RoutePathStorageInterface $target): array
    {
        $rows   = $source->all();
        $copied = 0;
        foreach ($rows as $definition) {
            if (($definition->id !== null && $target->findById($definition->id) instanceof RoutePathDefinition)
                || $target->find($definition->routeName, $definition->locale) instanceof RoutePathDefinition) {
                continue;
            }
            $target->save($definition->withVersion(null));
            ++$copied;
        }

        return [$copied, count($rows) - $copied];
    }

    /**
     * @return array{int, int} copied, already present
     */
    public static function copyRedirects(UrlRedirectStorageInterface $source, UrlRedirectStorageInterface $target): array
    {
        $rows   = $source->all();
        $copied = 0;
        foreach ($rows as $redirect) {
            $id = $redirect->getId();
            if (($id !== null && $target->findById($id) instanceof UrlRedirect)
                || $target->findBySource($redirect->getSourcePath()) instanceof UrlRedirect) {
                continue;
            }
            $target->save($redirect->setVersion(null));
            ++$copied;
        }

        return [$copied, count($rows) - $copied];
    }
}
