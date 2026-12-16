<?php

declare(strict_types=1);

namespace Nowo\RoutingKitBundle\Model;

use Nowo\RoutingKitBundle\Storage\StaleVersionException;

use function is_numeric;

/**
 * One stored path row keyed by (routeName, locale).
 *
 * Canonical definition is always conceptually /{_locale} + $path. `version` (since 1.21.0) is the optimistic
 * version of the stored row: 1 on insert, + 1 on every save.
 */
final class RoutePathDefinition
{
    public function __construct(
        public readonly string $routeName,
        public readonly string $locale,
        public readonly string $path,
        public readonly CanonicalStyle $canonicalStyle = CanonicalStyle::WithoutPrefix,
        public readonly TrailingSlashStyle $trailingSlash = TrailingSlashStyle::Omit,
        public readonly AliasMode $aliasMode = AliasMode::Redirect,
        public readonly bool $enabled = true,
        public readonly ?string $controller = null,
        public readonly ?string $id = null,
        public readonly ?int $version = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'              => $this->id,
            'route_name'      => $this->routeName,
            'locale'          => $this->locale,
            'path'            => $this->path,
            'canonical_style' => $this->canonicalStyle->value,
            'trailing_slash'  => $this->trailingSlash->value,
            'alias_mode'      => $this->aliasMode->value,
            'enabled'         => $this->enabled,
            'controller'      => $this->controller,
            'version'         => $this->version,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $canonical = CanonicalStyle::tryFrom((string) ($data['canonical_style'] ?? CanonicalStyle::WithoutPrefix->value))
            ?? CanonicalStyle::WithoutPrefix;
        $trailing = TrailingSlashStyle::tryFrom((string) ($data['trailing_slash'] ?? TrailingSlashStyle::Omit->value))
            ?? TrailingSlashStyle::Omit;
        $alias = AliasMode::tryFrom((string) ($data['alias_mode'] ?? AliasMode::Redirect->value))
            ?? AliasMode::Redirect;

        return new self(
            routeName: (string) ($data['route_name'] ?? ''),
            locale: (string) ($data['locale'] ?? ''),
            path: (string) ($data['path'] ?? '/'),
            canonicalStyle: $canonical,
            trailingSlash: $trailing,
            aliasMode: $alias,
            enabled: (bool) ($data['enabled'] ?? true),
            controller: isset($data['controller']) ? (string) $data['controller'] : null,
            id: isset($data['id']) ? (string) $data['id'] : null,
            version: isset($data['version']) && is_numeric($data['version']) && (int) $data['version'] > 0 ? (int) $data['version'] : null,
        );
    }

    public function withId(string $id): self
    {
        return new self(
            $this->routeName,
            $this->locale,
            $this->path,
            $this->canonicalStyle,
            $this->trailingSlash,
            $this->aliasMode,
            $this->enabled,
            $this->controller,
            $id,
            $this->version,
        );
    }

    /**
     * Copy with the optimistic version (since 1.21.0): the version the row had when it was read; a storage refuses to
     * save it when the stored row moved on ({@see StaleVersionException}). null = no
     * check (imports, legacy rows).
     */
    public function withVersion(?int $version): self
    {
        return new self(
            $this->routeName,
            $this->locale,
            $this->path,
            $this->canonicalStyle,
            $this->trailingSlash,
            $this->aliasMode,
            $this->enabled,
            $this->controller,
            $this->id,
            $version,
        );
    }

    public function withoutController(): self
    {
        return new self(
            $this->routeName,
            $this->locale,
            $this->path,
            $this->canonicalStyle,
            $this->trailingSlash,
            $this->aliasMode,
            $this->enabled,
            null,
            $this->id,
            $this->version,
        );
    }
}
