# Routing Kit Bundle — Baseline product specification

**Package**: `nowo-tech/routing-kit-bundle`  
**Last audited**: 2026-09-25  
**Inventory**: [`code-inventory.md`](code-inventory.md)  
**Integrator specification**: [`docs/SPEC-DRIVEN-DEVELOPMENT.md`](../../docs/SPEC-DRIVEN-DEVELOPMENT.md) (integrator docs: [installation](../../docs/INSTALLATION.md), [configuration](../../docs/CONFIGURATION.md), [usage](../../docs/USAGE.md))

## Overview

Routing Kit Bundle provides **DB-driven (pluggable) locale paths** for Symfony: dual `/foo` and `/{locale}/foo` access, admin-defined **canonical** URLs, a Twig CRUD panel, route-cache invalidation, and optional **SeoKit** path bridging.

## Functional requirements

| ID | Requirement |
| --- | --- |
| FR-01 | Path definitions are stored as one row per `(routeName, locale)`. |
| FR-02 | Stored paths never include `{_locale}`; the loader always applies `/{_locale}/…`. |
| FR-03 | Missing locale rows fall back to the **default locale** path for that route name. |
| FR-04 | `#[Routable]` marks offerable controller actions with name, params, and constraints. |
| FR-05 | CRUD validates path placeholders against `#[Routable]` declarations. |
| FR-06 | Default **filesystem JSON** storage; replaceable via `RoutePathStorageInterface`. |
| FR-07 | Locales come from YAML or a custom `LocaleProviderInterface`. |
| FR-08 | Twig **panel** lists/creates/edits/deletes paths and can clear the router cache. |
| FR-09 | Save/delete can auto-invalidate the router cache; panel also exposes a manual button. In long-running workers, invalidation rebuilds the in-process router and publishes a route-table version so peer workers refresh on the next main request (no `kernel.reset` required). |
| FR-10 | `type: nowo_routing_kit` loader registers/overwrites routes when imported last. |
| FR-11 | Canonical style (`without_prefix` / `with_prefix`) and alias mode (`redirect` / `alias`). |
| FR-12 | Optional root `/` redirect to the default-locale home. |
| FR-13 | Trailing-slash styles including redirect-to-omit / redirect-to-keep. |
| FR-14 | Bundle Twig namespace `NowoRoutingKitBundle`; app overrides win (REQ-TWIG-001). `@!NowoRoutingKitBundle` targets the bundle copy; admin chrome hooks per [`003-admin-chrome-hooks`](../003-admin-chrome-hooks/spec.md) (v1.7.0). |
| FR-15 | Path mutations dispatch `RoutePathDefinitionChangedEvent` (plain PHP: `id`, `routeName`, `locale`, `path`, `enabled`, `deleted`, `definition`) after the storage write, preceded until 2.0 by the deprecated `RoutePathsChangedEvent`. |
| FR-16 | Optional SeoKit bridge decorates `SeoPathBuilderInterface::pagePath`. |
| FR-17 | Panel POST actions validate CSRF when `CsrfTokenManagerInterface` is available. |
| FR-18 | Seven minimum translation locales for the panel domain `NowoRoutingKitBundle`. |
| FR-19 | Safe under FrankenPHP **worker** with the kernel **not** reset between requests: no per-request state leaks; panel path changes propagate to every worker sharing `%kernel.cache_dir%` on the next main request. |
| FR-20 | With `default_locale_unprefixed`, the default locale never appears in URLs: `DefaultLocaleRouter` generates bare URLs and `GET /{default}/…` answers a 301 to the bare twin (`DefaultLocalePrefixRedirectSubscriber`). |
| FR-21 | `CsrfProtectionPass` fails the container build when the panel is enabled without form CSRF protection (fail closed). |
| FR-22 | Operator URL redirects (opt-in `url_redirects`) per [`002-url-redirects`](../002-url-redirects/spec.md) `REQ-REDIR-001` … `REQ-REDIR-009`. |
| FR-23 | Hosts type against `RoutePathManagerInterface`, `PublicPathResolverInterface`, `UrlRedirectMatcherInterface` and `UrlRedirectManagerInterface` (aliased to the defaults, 1.17.0); ports, events and value objects carry no Doctrine / HttpFoundation / Form types (REQ-ARCH-001, [`docs/ARCHITECTURE.md`](../../docs/ARCHITECTURE.md)). |
| FR-24 | Concurrency (REQ-RUNTIME-003, [`docs/CONCURRENCY.md`](../../docs/CONCURRENCY.md)): every JSON store lock wait is bounded by `storage.lock_timeout` (`StorageLockTimeoutException`, a `TransientStorageFailure`); on the bundle's admin routes a lock timeout answers 409 (or `conflict_response.status`) + `X-Conflict-Code: CONFLICT_001` + `Retry-After`, or `CONFLICT_002` without `Retry-After` when the request had already written; host routes are never answered. |
| FR-25 | Header actions placement (1.19.0): `web_ui.header_actions` (`HeaderActionsPlacement`: `buttons` default, `page_actions`) places the header actions of the paths and redirects lists (New, Export, Import, Clear cache; New redirect) as a button each or as items of UiKit's square page-actions menu (split header, no filled primary button); the actions keep kind, target, POST + CSRF form, dialog opener and attributes, and a host compact header reads the same `PageHeader::$actions`. Needs UiKit 2.21+ (older keeps the buttons). Stateless. |
| FR-26 | Database storage and shared version marker (1.21.0): `storage.backend: doctrine` keeps route paths and URL redirects in DBAL tables (`storage.doctrine.connection`, `table_prefix`; exact-collation identifiers; platform upsert; optimistic `version`), `SharedVersionMarkerInterface` with file, database and PSR-6 adapters (request-scoped read, 32-hex validation) so every pod rebuilds its route table when the marker moves, and idempotent copy commands both ways (`nowo:routing-kit:storage:copy-to-database` / `copy-to-filesystem`, `--overwrite`). Tests: `tests/Integration/Doctrine/*`, `tests/Integration/SharedStorage/*` (group `databases`, run by `make test-with-db`). |

## User scenarios

### US-01 — Operator creates a path (P1)

**Given** a controller marked `#[Routable(name: 'app_about')]`  
**When** the operator saves locale `es` with path `/sobre-nosotros` and `with_prefix`  
**Then** `/es/sobre-nosotros` is registered and canonical for that locale.

### US-02 — Default locale without prefix (P1)

**Given** locale `en` is default and canonical style is `without_prefix`  
**When** path `/about` is saved  
**Then** both `/about` and `/en/about` are reachable; canonical is `/about` when alias mode is `redirect`.

### US-03 — Locale fallback (P2)

**Given** only the default-locale row exists for `app_about`  
**When** a visitor requests the Spanish twin  
**Then** the default path segment is reused under `/es/…`.

### US-04 — Cache clear (P1)

**Given** paths were changed in the panel  
**When** auto-invalidate is enabled (or the operator clicks clear cache)  
**Then** the Symfony router cache is cleared/warmed, and every FrankenPHP worker that shares the kernel cache directory serves the new table on its next main request (even when the kernel is not reset between requests).

### US-05 — SeoKit bridge (P3)

**Given** SeoKitBundle is installed and `seo_kit_bridge: true`  
**When** SeoKit resolves `pagePath(route, locale)`  
**Then** RoutingKit canonical paths take precedence when present.

## Out of scope

- Multisite / host-based routing.
- Shipping FrankenPHP as a runtime dependency.
- Mandatory Doctrine ORM (storage is pluggable).

## Key entities

- **`RoutePathDefinition`**: the stored path of one `(routeName, locale)` row, with a version.
- **`UrlRedirect`**: an operator-managed redirect from an old path to a new path or URL.
- **Path storage**: the pluggable store of both (filesystem or Doctrine DBAL are shipped).

## Assumptions

- The host application marks the controllers that operators may give paths to with `#[Routable]`.
- The host application restricts the panel path with Symfony Security; the bundle does not ship authentication.
- Instances that must see the same paths share the storage, and workers of one host share the kernel cache directory.

## Success criteria

| ID | Criterion |
| --- | --- |
| SC-01 | PHPUnit covers production PHP under `src/` (optional SeoKit bridge excluded when not installed). |
| SC-02 | PHPStan level 8 passes with `nowo-tech/phpstan-frankenphp` rulesets. |
| SC-03 | Demo FrankenPHP app boots; panel and sample `#[Routable]` pages smoke-test. |
| SC-04 | `code-inventory.md` maps 100% of production files under `src/` (**110/110**, 2026-12-17) to one or more `FR-*` IDs. |
| SC-05 | Unit tests prove two workers sharing a cache directory pick up a path change without `kernel.reset` (`WorkerRouteTableSyncTest`). |

## Validation

```bash
make qa
make phpstan
make test-coverage
```

## Traceability

- FR-01 … FR-03, FR-11 … FR-13: `tests/Unit/Routing/*`
- FR-04 … FR-05: `tests/Unit/Validation/*`, `tests/Unit/Discovery/*`
- FR-06: `tests/Unit/Storage/*`
- FR-07: `tests/Unit/Locale/*`
- FR-08 … FR-09, FR-17, FR-19: `tests/Unit/Controller/*`, `tests/Unit/Service/*`, `tests/Unit/Routing/WorkerRouteTableSyncTest.php`, `tests/Unit/Routing/RouteCacheInvalidatorTest.php`, `tests/Unit/EventSubscriber/RouteTableFreshnessSubscriberTest.php`
- FR-10: `tests/Unit/Routing/DbRouteLoaderTest.php`
- FR-14: `tests/Unit/DependencyInjection/Compiler/TwigPathsPassTest.php`
- FR-15: `tests/Unit/Service/RoutePathManagerTest.php`
- FR-23: `tests/Integration/Redirect/UrlRedirectManagerKernelTest.php`, `tests/Integration/Redirect/UrlRedirectPanelRaceKernelTest.php`
- FR-24: `tests/Unit/Storage/FileLockTest.php`, `tests/Unit/EventSubscriber/ConcurrencyConflictSubscriberTest.php`, `tests/Integration/Concurrency/FilesystemStoreRaceTest.php`, `tests/Integration/Concurrency/StorageLockConflictKernelTest.php`
- FR-16: `tests/Unit/Seo/*` (when SeoKit present) / coverage exclude otherwise
