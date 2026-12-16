<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Service;

use Nowo\RoutingKitBundle\Event\RoutePathDefinitionChangedEvent;
use Nowo\RoutingKitBundle\Event\RoutePathsChangedEvent;
use Nowo\RoutingKitBundle\Model\RoutePathDefinition;
use Nowo\RoutingKitBundle\Routing\RouteCacheInvalidator;
use Nowo\RoutingKitBundle\Storage\RoutePathStorageInterface;
use Nowo\RoutingKitBundle\Validation\RoutePathValidator;
use RuntimeException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function array_unique;
use function array_values;
use function count;
use function implode;
use function preg_match;
use function sprintf;

final class RoutePathManager implements RoutePathManagerInterface
{
    public function __construct(
        private readonly RoutePathStorageInterface $storage,
        private readonly RoutePathValidator $validator,
        private readonly RouteCacheInvalidator $cacheInvalidator,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly RoutePathConflictDetector $conflictDetector,
        private readonly bool $autoInvalidateCache = true,
        private readonly int $maxDefinitions = 500,
        private readonly bool $allowControllerOverride = false,
        private readonly bool $rejectConflicts = true,
    ) {
    }

    /**
     * @return list<RoutePathDefinition>
     */
    public function all(): array
    {
        return $this->storage->all();
    }

    public function get(string $id): ?RoutePathDefinition
    {
        return $this->storage->findById($id);
    }

    /**
     * @return list<string>
     */
    public function previewConflicts(RoutePathDefinition $definition): array
    {
        return $this->conflictDetector->conflictsFor($definition);
    }

    public function save(RoutePathDefinition $definition, bool $invalidateCache = true): RoutePathDefinition
    {
        $definition = $this->prepareDefinition($definition);
        $this->assertWithinLimit($definition);
        $this->assertNoConflicts([$definition], replaceAll: false);

        $saved = $this->storage->save($definition);
        $this->dispatchChanged($saved);

        if ($invalidateCache && $this->autoInvalidateCache) {
            $this->cacheInvalidator->invalidate();
        }

        return $saved;
    }

    /**
     * Import definitions through the same validation / limits / conflict rules as panel saves.
     *
     * @param list<RoutePathDefinition> $definitions
     */
    public function import(array $definitions, bool $replaceAll = false): int
    {
        $prepared = [];
        foreach ($definitions as $definition) {
            // An import replaces or merges rows: it never carries an edit's optimistic version (exports include it).
            $prepared[] = $this->prepareDefinition($definition->withVersion(null));
        }

        if ($replaceAll) {
            if (count($prepared) > $this->maxDefinitions) {
                throw new RuntimeException(sprintf('Maximum number of route path definitions reached (%d).', $this->maxDefinitions));
            }
        } else {
            $extra = 0;
            foreach ($prepared as $definition) {
                if ($definition->id === null || !$this->storage->findById($definition->id) instanceof RoutePathDefinition) {
                    ++$extra;
                }
            }
            if (count($this->storage->all()) + $extra > $this->maxDefinitions) {
                throw new RuntimeException(sprintf('Maximum number of route path definitions reached (%d).', $this->maxDefinitions));
            }
        }

        $this->assertNoConflicts($prepared, $replaceAll);

        if ($replaceAll) {
            // Read before the write: a row saved concurrently between the two calls gets no deleted event (the
            // storage port has no "replace and return the removed rows" call).
            $previous  = $this->storage->all();
            $savedRows = $this->storage->replaceAll($prepared);
            $kept      = [];
            foreach ($savedRows as $saved) {
                $kept[(string) $saved->id] = true;
            }
            // Since 1.15: the rows the import removed get their `deleted: true` event first, then the saved rows, so a
            // projection keyed by (route, locale) does not drop a row an import re-created under a new id.
            foreach ($previous as $removed) {
                if (!isset($kept[(string) $removed->id])) {
                    $this->dispatchChanged($removed, deleted: true);
                }
            }
            foreach ($savedRows as $saved) {
                $this->dispatchChanged($saved);
            }
        } else {
            $this->importMerge($prepared);
        }

        if ($this->autoInvalidateCache) {
            $this->cacheInvalidator->invalidate();
        }

        return count($prepared);
    }

    /**
     * Merge import: one save per row, so not atomic as a whole. When a row fails (for example a storage lock wait
     * that ran out, CONFLICT_002) after earlier rows were saved, the route cache is still invalidated, so the saved
     * rows go live; the original failure is rethrown, even when the invalidation itself fails (the route-table version
     * file is written before the router warm-up, so other workers still pick the change up).
     *
     * @param list<RoutePathDefinition> $prepared
     */
    private function importMerge(array $prepared): void
    {
        $saved = 0;

        try {
            foreach ($prepared as $definition) {
                $this->dispatchChanged($this->storage->save($definition));
                ++$saved;
            }
        } catch (Throwable $failure) {
            if ($saved > 0 && $this->autoInvalidateCache) {
                try {
                    $this->cacheInvalidator->invalidate();
                } catch (Throwable) {
                    // Keep the original failure: it is the one the caller must answer (409 CONFLICT_002, 400...).
                }
            }

            throw $failure;
        }
    }

    public function delete(string $id, bool $invalidateCache = true): void
    {
        $existing = $this->storage->findById($id);
        $this->storage->delete($id);
        if ($existing instanceof RoutePathDefinition) {
            $this->dispatchChanged($existing, deleted: true);
        }

        if ($invalidateCache && $this->autoInvalidateCache) {
            $this->cacheInvalidator->invalidate();
        }
    }

    public function clearCache(): void
    {
        $this->cacheInvalidator->invalidate();
    }

    /**
     * The deprecated framework-typed event first (BC order), then its plain twin (since 1.17.0).
     */
    private function dispatchChanged(RoutePathDefinition $definition, bool $deleted = false): void
    {
        $this->eventDispatcher->dispatch(new RoutePathsChangedEvent($definition, $deleted));
        $this->eventDispatcher->dispatch(RoutePathDefinitionChangedEvent::fromDefinition($definition, $deleted));
    }

    private function prepareDefinition(RoutePathDefinition $definition): RoutePathDefinition
    {
        if (!$this->allowControllerOverride) {
            $definition = $definition->withoutController();
        }

        if ($definition->id !== null && $definition->id !== '' && preg_match('/^[A-Za-z0-9_.-]+$/', $definition->id) !== 1) {
            throw new RuntimeException('Invalid route path id: use only letters, digits, underscore, dot, or hyphen.');
        }

        $errors = $this->validator->validate(
            $definition->routeName,
            $definition->path,
            $definition->locale,
            $definition->controller,
        );
        if ($errors !== []) {
            throw new RuntimeException('Invalid route path: ' . implode(' ', $errors));
        }

        return $definition;
    }

    private function assertWithinLimit(RoutePathDefinition $definition): void
    {
        if ($definition->id === null && count($this->storage->all()) >= $this->maxDefinitions) {
            throw new RuntimeException(sprintf('Maximum number of route path definitions reached (%d).', $this->maxDefinitions));
        }
    }

    /**
     * @param list<RoutePathDefinition> $definitions
     */
    private function assertNoConflicts(array $definitions, bool $replaceAll): void
    {
        if (!$this->rejectConflicts) {
            return;
        }

        $messages = $this->conflictDetector->conflictsWithin($definitions);
        if (!$replaceAll) {
            foreach ($definitions as $definition) {
                foreach ($this->conflictDetector->conflictsFor($definition) as $message) {
                    $messages[] = $message;
                }
            }
        }

        $messages = array_values(array_unique($messages));
        if ($messages !== []) {
            throw new RuntimeException('Path conflicts: ' . implode(' ', $messages));
        }
    }
}
