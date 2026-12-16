# Usage

## Table of contents

- [Mark offerable controllers](#mark-offerable-controllers)
- [Path rows](#path-rows)
- [Panel](#panel)
- [SeoKitBundle](#seokitbundle)
- [URL redirects](#url-redirects)
- [Custom storage / locales](#custom-storage--locales)
- [Several hosts or pods](#several-hosts-or-pods)
- [Using it from a DDD / hexagonal application](#using-it-from-a-ddd--hexagonal-application)
- [Default locale without prefix](#default-locale-without-prefix)
- [Overriding templates (REQ-TWIG-001)](#overriding-templates-req-twig-001)
- [Customising the admin chrome](#customising-the-admin-chrome)

## Mark offerable controllers

```php
use Nowo\RoutingKitBundle\Attribute\Routable;
use Nowo\RoutingKitBundle\Attribute\RouteParam;

final class BlogController
{
    #[Routable(
        name: 'app_blog_show',
        params: [
            new RouteParam('slug', required: true, requirement: '[a-z0-9-]+'),
        ],
    )]
    public function show(string $slug): Response
    {
        // …
    }
}
```

The CRUD panel only lists `#[Routable]` actions. On save, path placeholders are validated against declared params (required, requirement regex, enum).

## Path rows

Each row is `(route_name, locale)`:

- **path** — always without `{_locale}` (e.g. `/about`, `/blog/{slug}`).
- **canonical_style** — `without_prefix` (`/about`) or `with_prefix` (`/en/about`).
- **alias_mode** — `redirect` (non-canonical → canonical) or `alias` (both 200).
- **trailing_slash** — `omit` / `keep` / `redirect_to_omit` / `redirect_to_keep`.

If locale `es` has no row, the **default locale** path is reused under `/es/…`.

Loaded Symfony routes are named `{route_name}.{locale}` with `_canonical_route` set to `route_name`. Prefer:

```twig
{{ path('app_blog_show', { _locale: 'en', slug: 'hello' }) }}
```

## Panel

- List / create / edit / delete at `/_routing` (configurable `web_ui.path_prefix`). Pages extend the UiKit page scaffolds (REQ-UI-003): see [TEMPLATES.md](TEMPLATES.md).
- **Clear routing cache** button; saves/deletes also invalidate when `auto_invalidate_cache: true`.
- Signed **Export** / **Import** (HMAC): export is POST + CSRF; import validates rows like panel saves (allowlists, conflicts, max rows). Signing key must be ≥32 characters (`panel.export_signing_key` or `kernel.secret`).
- Toolbar, import, and per-row delete actions use Symfony Form Types (CSRF-only `RoutingPanelActionType`, `RoutingPanelImportType`). Every panel form type is a FormKit Type (`#[FormKitConfig('routing_kit')]` + `FormOptionsTrait`) themed by the FormKit profile `routing_kit` ([CONFIGURATION](CONFIGURATION.md)); `nowo-tech/form-kit-bundle` is required and `NowoFormKitBundle` must be registered. Export / clear cache / delete are UiKit `Action`s carrying their CSRF form; deletes open the UiKit confirm dialog (no inline JavaScript). The import form is the `import_form` context variable.
- Forms (REQ-TWIG-003 / REQ-TWIG-005): every panel form is rendered with `form_start`, the rendered-aware child loop `{% for child in form %}{% if not child.rendered %}{{ form_row(child) }}{% endif %}{% endfor %}` (custom rows such as the import textarea first) and `form_end`. Host overrides and the demo must not reintroduce raw `<form>` / `<input>` / `<textarea>` / `<select>`; `make check-no-raw-html-form` (part of `make release-check`) fails on them, with only the bundle form theme `panel/_form_theme.html.twig` allowlisted.
- Index list paginates with `panel.list_page_size` (default 50).
- Private access: prefer `security.access_roles` (e.g. `[ROLE_ADMIN]`); `panel.role` is a deprecated alias. `allow_unauthenticated: true` shows an **UNSAFE** warning (demo / trusted networks only). Also firewall the path prefix in the host app.
- Host chrome without forking pages: point `nowo_ui_kit.layouts.admin` at your layout and theme `nowo_ui_kit.theme` once for every bundle. See [CONFIGURATION.md](CONFIGURATION.md#host-app-ui-integration-req-ui-003).

## SeoKitBundle

When `nowo-tech/seo-kit-bundle` is installed and `seo_kit_bridge: true` (default), RoutingKit decorates `SeoPathBuilderInterface` so `pagePath(route, locale)` returns the **canonical** public path from RoutingKit storage (fallback to SeoKit config).

Requires SeoKit with `SeoPathBuilderInterface` (RoutingKit-compatible SeoKit). Keep `default_locale` / `locales` aligned between both bundles.

You can also inject:

```php
Nowo\RoutingKitBundle\Seo\RoutingKitSeoPathProvider::pagePath($route, $locale)
```

Prefer a single route loader owner (RoutingKit) for the same pages.

## URL redirects

Opt-in (`url_redirects.enabled: true`): operators redirect retired public URLs to a new path or URL from `{web_ui.path_prefix}/redirects`. Slug routes need a `LivePathCheckerInterface` so deleted content can be redirected. Full guide: [REDIRECTS.md](REDIRECTS.md).

## Custom storage / locales

```yaml
nowo_routing_kit:
    locale_provider: App\Locale\DatabaseLocaleProvider
    storage:
        path_storage: App\Routing\DoctrineRoutePathStorage
```

Implement `LocaleProviderInterface` and `RoutePathStorageInterface` (including `replaceAll()` since 1.1.1).

## Several hosts or pods

Since 1.21.0 the route paths and URL redirects can live in the database (`storage.backend: doctrine`, see
[CONFIGURATION.md](CONFIGURATION.md#several-hosts-or-pods)). Move an existing install in this order, so no pod ever
serves empty tables:

1. Install `doctrine/dbal` and `nowo-tech/transaction-doctrine` (^1.10). Keep `storage.backend: filesystem` for now.
2. Create the tables and copy the files, still on the filesystem backend:

   ```bash
   php bin/console nowo:routing-kit:storage:copy-to-database --create-tables
   ```

   With doctrine/orm you can create the tables with `doctrine:migrations:diff` / `migrate` instead (the ORM listener
   adds them once the backend is switched; `--create-tables` works at any time and tolerates another pod running it at
   once). The copy runs in one transaction (all rows or none). Rows keep their ids and hit counts. A row whose id,
   (route, locale) or source path is already in the database is left as it is, so a second run copies nothing; with
   `--overwrite` it takes the values of the files instead (the files win; the row keeps its id and its version is
   bumped). Every run ends by publishing both version markers, also when nothing was copied.
3. Freeze edits (panel and scripts) during the switch. Deploy with `storage.backend: doctrine`. If the files were
   edited after step 2, run the copy again with `--overwrite` (without it, rows already in the database are skipped,
   so those edits would be lost); it also publishes the markers, so every pod reloads from the database.
4. Check the panel and a few public paths. Keep the JSON files until you have verified the move: they are the way back.

The way back: freeze edits, then run `php bin/console nowo:routing-kit:storage:copy-to-filesystem --overwrite` while
the backend is still `doctrine`, as the web-server user (the JSON files it creates are readable by their owner only).
It copies the database rows into `storage.paths_file` and `url_redirects.file`; `--overwrite` makes the rows edited on
the database replace the older ones in the files (without it, rows the files already have are skipped and those edits
are lost). Then deploy with `storage.backend: filesystem`. A row deleted on one side is not deleted on the other.
Both commands are only registered when the configured DBAL connection exists.

Concurrent edits: every row has an optimistic `version`. The panel's edit forms carry the version they were rendered
with; when another request saved or deleted the row in between, the save is refused with
`Nowo\RoutingKitBundle\Storage\StaleVersionException` and the admin route answers **409** with
`X-Conflict-Code: CONFLICT_001` and `Retry-After` (reload the row and submit again). Host code does the same by passing
the version it read: `RoutePathDefinition::withVersion()`, or `UrlRedirectData::$version` to
`UrlRedirectManagerInterface::save()`. Without a version the save is not checked (imports, scripts). Deletes are
not version-checked: a delete removes the row whatever its version.

The shared version marker is a port, `Nowo\RoutingKitBundle\Application\Port\SharedVersionMarkerInterface`
(`current(name)`, `currentAll(names)`, `publish(name)`); a host can alias it to its own adapter. The bundle services
read it through `RequestScopedVersionMarker` (one read per request, values validated).

## Using it from a DDD / hexagonal application

RoutingKit is an **infrastructure + presentation** bundle: it owns URL data (route path rows, URL redirects), not
your domain. It never references your entities and needs no Doctrine mapping, no `resolve_target_entities` and no
base class. Keep it out of your domain layer and wire it from your infrastructure layer.

**Persistence (ports).** The defaults are JSON files. To store rows in your own database, implement the ports in
your infrastructure layer and point the config at them:

- `Nowo\RoutingKitBundle\Storage\RoutePathStorageInterface` → `nowo_routing_kit.storage.path_storage`
- `Nowo\RoutingKitBundle\Storage\UrlRedirectStorageInterface` → `nowo_routing_kit.url_redirects.storage`
- `Nowo\RoutingKitBundle\Locale\LocaleProviderInterface` → `nowo_routing_kit.locale_provider`

The ports exchange the bundle's own models (`RoutePathDefinition`, `UrlRedirect`); map them to your rows in the
adapter. Who changed a row is stored as the user identifier string, never a user entity.

**Asking your domain (SPI).** Implement `Nowo\RoutingKitBundle\Redirect\LivePathCheckerInterface` (autoconfigured)
to tell the redirect validator whether a matched route still points to something live:

```php
final class ProductLivePathChecker implements LivePathCheckerInterface
{
    public function __construct(private ProductCatalog $catalog) {} // your domain port

    public function isLive(string $route, array $parameters): ?bool
    {
        if ($route !== 'product_show') {
            return null; // not mine, let other checkers decide
        }

        return $this->catalog->isPublished((string) ($parameters['slug'] ?? ''));
    }
}
```

Panel access goes through `RoutingKitAccessCheckerInterface::canAccess(object $user)`
(`nowo_routing_kit.security.access_checker`).

**Reacting to changes.** `Nowo\RoutingKitBundle\Event\RoutePathDefinitionChangedEvent` (since 1.17.0: `id`,
`routeName`, `locale`, `path`, `enabled`, `deleted`, `definition`; plain PHP) is dispatched for every path saved,
imported or deleted through `RoutePathManagerInterface`, including (since 1.15) a `deleted: true` event for each row a
replace-all import removed. The deprecated `RoutePathsChangedEvent` (`definition`, `deleted`) is still dispatched right
before it until 2.0. URL redirect writes through `UrlRedirectManagerInterface` (the panel or your own code, since
1.17.0) dispatch `Nowo\RoutingKitBundle\Event\UrlRedirectChangedEvent` (since 1.15) after the storage write: scalars only
(`redirectId`, `sourcePath`, `action` = `created` / `updated` / `deleted`, `actorId`, `occurredAt`). Listen to them
in your infrastructure layer to update projections or write an audit. Key projections by `definition->id` /
`redirectId`: a replace-all import sends the deletions first, then the saved rows, and an import from another
environment re-creates rows under new ids. A listener that throws on a redirect event is logged; the write stands. Redirect hit counting can go through Messenger
(`RecordRedirectHit`) when `url_redirects.hits.message_bus` is set.

**Application services.** Write from your own code through `Nowo\RoutingKitBundle\Service\RoutePathManagerInterface`
and (since 1.17.0) `Nowo\RoutingKitBundle\Redirect\UrlRedirectManagerInterface`, never through the storages directly:
they validate, invalidate the caches and dispatch the events exactly like the panel. `RoutePathManagerInterface`,
`UrlRedirectManagerInterface`, `PublicPathResolverInterface` and `UrlRedirectMatcherInterface` are aliased to the
defaults; alias them to replace or decorate one. Ports, extension points and the Symfony / DDD wiring:
[ARCHITECTURE.md](ARCHITECTURE.md).

## Default locale without prefix

`register_unprefixed_default` (on by default) serves RoutingKit's own stored paths without `/{locale}` for the default
locale. Routes of the app and of other bundles keep their `/{_locale}/…` path; when one of them has a **bare twin**
named `<route>_unlocalized` (AuthKit / SiteBackup with `locale.in_path: both`, or your own), opt in:

```yaml
nowo_routing_kit:
    default_locale: '%default_locale%'
    default_locale_unprefixed: true
    # or:
    # default_locale_unprefixed:
    #     twin_suffix: _unlocalized
    #     redirect_prefixed: true     # 301 /{default}/… → bare URL
    #     redirect_status: 301
```

```php
// A page with a bare twin for the default locale:
#[Route('/{_locale}/legal/privacy', name: 'legal_privacy', requirements: ['_locale' => 'en|es'])]
#[Route('/legal/privacy', name: 'legal_privacy_unlocalized', defaults: ['_locale' => '%default_locale%'])]
public function privacy(): Response { /* … */ }
```

- `path('legal_privacy')` / `generate('legal_privacy', ['_locale' => 'en'])` → `/legal/privacy` when `en` is the default
  locale (explicit `_locale`, or the request context's); `/es/legal/privacy` for `es`. Every generator follows (Twig,
  controllers, redirects, e-mails, other bundles). Routes without a twin are generated unchanged.
- `GET /en/legal/privacy?x=1` → `301 /legal/privacy?x=1`. POST is never redirected.
- The "no twin" lookups are memoized per process (the route set only changes with the cache); RoutingKit's route-table
  invalidation clears the memo with the router state, so it is safe in FrankenPHP / RoadRunner workers.

## Overriding templates (REQ-TWIG-001)

Twig namespace: **`NowoRoutingKitBundle`**. Application files under `templates/bundles/NowoRoutingKitBundle/` **always win**.

**Freeze rule:** a full-file override hides vendor updates for that `<subpath>` until you delete or merge it. Theme the UiKit scaffolds and slots instead (see [Customising the admin chrome](#customising-the-admin-chrome)); if you must change one page, set `web_ui.templates.<page>` to a template that `{% extends '@!NowoRoutingKitBundle/<subpath>' %}` and redefines one data block.

| Subpath | Purpose |
| --- | --- |
| `panel/index.html.twig` | Route paths list (`page/list`) |
| `panel/form.html.twig` | Route path create / edit (`page/form`) |
| `panel/redirects/index.html.twig`, `form.html.twig` | URL redirects list / form (`page/list`, `page/form`) |
| `panel/delete.html.twig`, `panel/redirects/delete.html.twig` | No-JS delete confirmations (`page/confirm`) |
| `panel/_notices.html.twig`, `_import_form.html.twig` | Notices, import form (see [TEMPLATES.md](TEMPLATES.md#bundle-partials)); the section tabs are `page.header.tabs` (UiKit area nav) |

**Procedure:** copy the vendor file to `templates/bundles/NowoRoutingKitBundle/<subpath>`, then `php bin/console cache:clear` if needed.

## Customising the admin chrome

Since **1.9** the panel follows the UiKit 2.1 page contract (REQ-UI-003): a host themes each **view type** once in
UiKit and the panel inherits it — no RoutingKit-specific chrome configuration is needed.

1. **Layout** — `nowo_ui_kit.layouts.admin` (a one-file bridge into your base layout that renders the canonical
   `nowo_ui_*` blocks). `web_ui.layout_template` only when the panel needs a different layout than the other bundles.
2. **Theme** — `nowo_ui_kit.theme.tokens` and `theme.classes` (slots `btn_primary`, `table`, `badge_success`,
   `action_danger`, `tabs`…) for all bundles; `theme.bundles.NowoRoutingKitBundle` for exceptions of this bundle
   only; `theme.partials` to replace a UiKit partial (`page_header`, `pagination`, `tabs`, `dialog`…).
3. **Scaffolds** — `templates/bundles/NowoUiKitBundle/page/list.html.twig` (or `form`, `confirm`) re-skins every list /
   form / confirm page of every bundle.
4. **Options** — `web_ui.import_display: inline` (card instead of the default dialog), `web_ui.show_row_count: true`,
   `web_ui.primary_action_last: true`, `web_ui.header_actions: page_actions` (New / Export / Clear cache / Import as
   UiKit `View\Action` items of the page-actions menu instead of header buttons; default `buttons`).
   Row actions follow `nowo_ui_kit.row_actions_display` / `icon_set`.
5. **One page** — `web_ui.templates.<page>` with a template that extends `@!NowoRoutingKitBundle/…` and redefines a
   data block ([TEMPLATES.md](TEMPLATES.md)).

Example:

```yaml
nowo_ui_kit:
    css_framework: tailwind
    layouts:
        admin: 'admin/layout.html.twig'
    theme:
        tokens: { primary: 'var(--color-brand)', radius: '0.5rem' }
        classes:
            btn_primary: 'btn-primary'
            table: 'data-table w-full text-sm'
            action_danger: 'text-red-700'
        bundles:
            NowoRoutingKitBundle:
                classes: { table: 'data-table data-table--dense' }

nowo_routing_kit:
    web_ui:
        import_display: inline
        primary_action_last: true
```

```twig
{# templates/routing/paths.html.twig — nowo_routing_kit.web_ui.templates.index #}
{% extends '@!NowoRoutingKitBundle/panel/index.html.twig' %}
{% block nowo_ui_list_after %}{% endblock %}   {# hide the inline import card #}
```

The 1.x hooks (`web_ui.classes`, `web_ui.partials`, `ui_kit_assets`, `main_landmark`, `delete_confirm_attr`, the
`rk_*` blocks and the `rk_page_header_in_layout` / `rk_title_suffix` layout contract) are deprecated or gone; the
mapping to UiKit slots and blocks is in [UPGRADING.md](UPGRADING.md#to-190).
