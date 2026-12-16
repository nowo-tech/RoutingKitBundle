<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Infrastructure\Console;

use Nowo\RoutingKitBundle\Model\RoutePathDefinition;
use Nowo\RoutingKitBundle\Model\UrlRedirect;
use Nowo\RoutingKitBundle\Storage\RoutePathStorageInterface;
use Nowo\RoutingKitBundle\Storage\UrlRedirectStorageInterface;

/**
 * Row copy of the two storage commands (since 1.21.0). A row whose id, (route, locale) or source path is already in the
 * target is left as it is, so a second run copies nothing; with `--overwrite` it takes the source's values instead (the
 * source wins, the target id is kept and its version bumped). New rows keep their ids; redirect hit counts are copied;
 * the optimistic version restarts in the target. Stateless.
 *
 * @internal
 */
final class StorageCopier
{
    /**
     * A source row is matched in the target by id, then by (route, locale). Without $overwrite a matched row is left
     * as it is; with it, the matched row takes the source's values (keeping the target id; the source wins and the
     * row version is bumped).
     *
     * @return array{int, int, int} copied, overwritten, skipped
     */
    public static function copyPaths(RoutePathStorageInterface $source, RoutePathStorageInterface $target, bool $overwrite = false): array
    {
        $copied = $overwritten = $skipped = 0;
        foreach ($source->all() as $definition) {
            $existing = ($definition->id !== null ? $target->findById($definition->id) : null)
                ?? $target->find($definition->routeName, $definition->locale);
            if (!$existing instanceof RoutePathDefinition) {
                $target->save($definition->withVersion(null));
                ++$copied;
            } elseif ($overwrite && $existing->id !== null) {
                $target->save($definition->withId($existing->id)->withVersion(null));
                ++$overwritten;
            } else {
                ++$skipped;
            }
        }

        return [$copied, $overwritten, $skipped];
    }

    /**
     * Same rules for URL redirects, matched by id, then by source path.
     *
     * @return array{int, int, int} copied, overwritten, skipped
     */
    public static function copyRedirects(UrlRedirectStorageInterface $source, UrlRedirectStorageInterface $target, bool $overwrite = false): array
    {
        $copied = $overwritten = $skipped = 0;
        foreach ($source->all() as $redirect) {
            $id       = $redirect->getId();
            $existing = ($id !== null ? $target->findById($id) : null) ?? $target->findBySource($redirect->getSourcePath());
            if (!$existing instanceof UrlRedirect) {
                $target->save($redirect->setVersion(null));
                ++$copied;
            } elseif ($overwrite && $existing->getId() !== null) {
                $target->save($redirect->setId($existing->getId())->setVersion(null));
                ++$overwritten;
            } else {
                ++$skipped;
            }
        }

        return [$copied, $overwritten, $skipped];
    }
}
