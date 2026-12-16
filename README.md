# Routing Kit Bundle

[![CI](https://github.com/nowo-tech/RoutingKitBundle/actions/workflows/ci.yml/badge.svg)](https://github.com/nowo-tech/RoutingKitBundle/actions/workflows/ci.yml) [![Packagist Version](https://img.shields.io/packagist/v/nowo-tech/routing-kit-bundle.svg?style=flat)](https://packagist.org/packages/nowo-tech/routing-kit-bundle) [![Packagist Downloads](https://img.shields.io/packagist/dt/nowo-tech/routing-kit-bundle.svg)](https://packagist.org/packages/nowo-tech/routing-kit-bundle) [![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE) [![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php)](https://php.net) [![Symfony](https://img.shields.io/badge/Symfony-7.4%20%7C%208.0%20%7C%208.1%2B-000000?logo=symfony)](https://symfony.com) [![GitHub stars](https://img.shields.io/github/stars/nowo-tech/RoutingKitBundle.svg?style=social&label=Star)](https://github.com/nowo-tech/RoutingKitBundle) [![Coverage](https://img.shields.io/badge/Coverage-100%25-brightgreen)](#tests-and-coverage)

> ⭐ **Found this useful?** [Install from Packagist](https://packagist.org/packages/nowo-tech/routing-kit-bundle) · Give it a **star** on [GitHub](https://github.com/nowo-tech/RoutingKitBundle) so more developers can find it.

**Routing Kit Bundle** — DB-driven (pluggable storage) **locale paths** for Symfony: dual `/foo` + `/{locale}/foo` access, admin-defined **canonical** URLs, Twig CRUD panel, route-cache invalidation, and **SeoKitBundle** path bridge. Tested on Symfony **7.4**, **8.0**, and **8.1** · PHP 8.2+ (Symfony 8.x requires PHP 8.4+).

![FrankenPHP Friendly Worker Mode](docs/images/frankenphp-friendly.png)

This bundle is **FrankenPHP worker mode friendly**.

<table>
  <tr>
    <td align="center" width="50%">
      <img src="docs/images/demo/paths-list.webp" alt="Routing Kit panel: Routes tab listing locale paths per route (route and path in monospace, locale, canonical style, Yes badge, icon edit/delete actions), header actions New path / Export / Clear routing cache / Import, pagination summary, Symfony profiler toolbar" />
      <br /><sub>Locale paths per route — canonical style, enabled state, icon row actions</sub>
    </td>
    <td align="center" width="50%">
      <img src="docs/images/demo/redirects-confirm.webp" alt="Routing Kit panel: Redirects tab with old paths, targets, hit counts and notes, and the UiKit confirm dialog 'Delete redirect /promo-2025?' open over the list" />
      <br /><sub>Operator URL redirects — delete through the UiKit confirm dialog</sub>
    </td>
  </tr>
  <tr>
    <td align="center" colspan="2">
      <img src="docs/images/demo/import-dialog.webp" alt="Routing Kit panel: signed JSON import dialog over the paths list, full-width payload textarea, Replace all existing rows checkbox, Cancel and Import in the dialog footer" width="50%" />
      <br /><sub>Signed JSON import in the UiKit dialog (<code>web_ui.import_display: modal</code>, default)</sub>
    </td>
  </tr>
</table>

## Features

- **Storage** — One row per `(routeName, locale)`; filesystem JSON by default; database tables through Doctrine DBAL with `storage.backend: doctrine` (several hosts or pods, shared version marker, idempotent copy command; see [docs/CONFIGURATION.md](docs/CONFIGURATION.md#several-hosts-or-pods)); swap via `RoutePathStorageInterface`.
- **Locales** — YAML `default_locale` + `locales`, or a custom `LocaleProviderInterface`.
- **Canonical definition** — Paths stored without `{_locale}`; the loader always builds `/{_locale}/…`.
- **Styles** — `canonical_style`, trailing slash, alias mode (`redirect` / `alias`).
- **Fallback** — Missing locale row → default-locale path for that route name.
- **`#[Routable]`** — Controllers offered in the CRUD; params + constraints validated on save.
- **Loader** — `type: nowo_routing_kit` registers `{name}.{locale}` with `_canonical_route` (import last).
- **Panel** — Twig CRUD under `/_routing` on the **UiKit page contract** (list / form / confirm scaffolds, themed once in `nowo_ui_kit` for every bundle; see [docs/TEMPLATES.md](docs/TEMPLATES.md)) + Symfony forms (FormKit) for create/edit, export, import, and clear-cache actions (auto invalidation after save/delete). Protect with `security.access_roles` (default `[ROLE_ADMIN]`) / `allow_unauthenticated`.
- **Default locale without prefix** (opt-in, `default_locale_unprefixed`) — Router decorator: the default locale generates the bare twin `<route>_unlocalized` of any route that has one (AuthKit / SiteBackup / app routes), and `GET /{default}/…` 301s to it. See [docs/USAGE.md](docs/USAGE.md#default-locale-without-prefix).
- **SeoKit** — Optional bridge decorates `SeoPathBuilderInterface` for canonical/hreflang paths.
- **URL redirects** (opt-in, `url_redirects.enabled`) — Operator-managed old path → new path / URL redirects applied before routing, with a panel section at `/_routing/redirects`, protected paths, live-page detection (`LivePathCheckerInterface`), hit counting (sync or Messenger) and pluggable storage. See [docs/REDIRECTS.md](docs/REDIRECTS.md).

## Installation

```bash
composer require nowo-tech/routing-kit-bundle
```

With **Symfony Flex**, the recipe registers the bundle and adds config (see `.symfony/recipe`). Without Flex, see [docs/INSTALLATION.md](docs/INSTALLATION.md).

```yaml
# config/routes.yaml — panel, then app routes, then DB loader LAST
nowo_routing_kit_panel:
    resource: '@NowoRoutingKitBundle/Resources/config/routes.yaml'

# … application routes …

nowo_routing_kit_db:
    resource: .
    type: nowo_routing_kit
```

The loader registers `{name}.{locale}` with `_canonical_route`. Protect `/_routing` with your firewall.

## Requirements

- PHP `>=8.2` (<8.7); **Symfony 8.0** and **8.1** require **PHP 8.4+**
- Symfony **7.4**, **8.0**, or **8.1**
- Twig for the CRUD panel templates

## Configuration

```yaml
nowo_routing_kit:
    default_locale: en
    locales: [en, es]
    web_ui:
        path_prefix: /_routing      # panel pages render in nowo_ui_kit.layouts.admin
    redirects:
        canonical_enabled: true
    seo_kit_bridge: true
    url_redirects:
        enabled: false   # opt-in operator redirects (docs/REDIRECTS.md)
```

## Usage

```php
use Nowo\RoutingKitBundle\Attribute\Routable;
use Nowo\RoutingKitBundle\Attribute\RouteParam;

#[Routable(name: 'app_about')]
public function about(): Response { … }

#[Routable(name: 'app_blog_show', params: [
    new RouteParam('slug', required: true, requirement: '[a-z0-9-]+'),
])]
public function show(string $slug): Response { … }
```

Open `/_routing` to manage paths. See [docs/USAGE.md](docs/USAGE.md).

## Development

```bash
make up
make install
make test
make cs-check
make phpstan
make igor
make release-check
```

Install git hooks once per clone: `make setup-hooks` (REQ-GIT-001).

### Demos

```bash
make -C demo up-symfony8
```

Open http://localhost:8058 — panel at `/_routing`. FrankenPHP mode is controlled by `FRANKENPHP_MODE` (`classic` \| `worker`, default **worker**) in the demo `.env`.

Playwright e2e of the panel and the README screenshots (REQ-DEMO-013):

```bash
make -C demo/symfony8 test-e2e
make -C demo/symfony8 demo-screenshots   # refreshes docs/images/demo/*.webp
```

## Documentation

- [Installation](docs/INSTALLATION.md)
- [Configuration](docs/CONFIGURATION.md)
- [Usage](docs/USAGE.md)
- [Architecture: ports, extension points, Symfony and DDD hosts](docs/ARCHITECTURE.md)
- [Contributing](docs/CONTRIBUTING.md)
- [Code of Conduct](CODE_OF_CONDUCT.md)
- [Changelog](docs/CHANGELOG.md)
- [Upgrading](docs/UPGRADING.md)
- [Release](docs/RELEASE.md)
- [Security](docs/SECURITY.md)
- [Engram](docs/ENGRAM.md)
- [Spec-driven development](docs/SPEC-DRIVEN-DEVELOPMENT.md)
- [GitHub Spec Kit](docs/SPEC-KIT.md)

### Additional documentation

- [Customising the admin chrome](docs/USAGE.md#customising-the-admin-chrome) — UiKit layout and theme; no page copies
- [Templates](docs/TEMPLATES.md) — panel pages → UiKit scaffolds, view models, data blocks (REQ-UI-003)
- [URL redirects](docs/REDIRECTS.md)
- [Concurrency (REQ-RUNTIME-003)](docs/CONCURRENCY.md) — bounded file locks, 409 + `X-Conflict-Code`, multi-server limits
- [PSR evaluation (REQ-CS-007)](docs/PSR.md)
- [Demo (FrankenPHP)](docs/DEMO-FRANKENPHP.md)
- [GitHub Actions CI requirements](docs/GITHUB_CI.md)

## Tests and coverage

PHPUnit with **100%** line coverage of production PHP under `src/` (optional SeoKit bridge files excluded when SeoKit is not a require-dev dependency):

```bash
make test-coverage
make coverage-check
```

- PHP: **100%** lines (PHPUnit unit + integration kernels; gate 100% in CI `Code Coverage`)
- TS/JS: N/A (no TypeScript / JavaScript in the bundle; the demo's Playwright e2e specs are not coverage-measured)
- Python: N/A

## License

MIT
