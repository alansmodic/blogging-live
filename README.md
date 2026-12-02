# Blogging Live

Blogging Live is a portable WordPress plugin for publishing fast-moving event coverage as a structured stream of individual updates.

It provides the reusable parts of a liveblog system—content modeling, editorial tools, server rendering, a REST feed, polling, caching, and extension contracts—while leaving publisher-specific advertising, analytics, notifications, identity systems, and delivery infrastructure to integrations.

## Why this approach

Blogging Live uses WordPress posts and post relationships instead of introducing a separate content platform or custom database tables.

```text
Public host post
└── blogging_live container
    ├── blogging_live_entry
    ├── blogging_live_entry
    └── blogging_live_entry
```

- The **host post** is the public article, page, or custom post type readers visit.
- The **Blogging Live container** is a child of the host and stores event-level state such as status, dates, display order, polling interval, and last-updated time.
- Each **update** is a child of the container and uses the normal block editor, authors, revisions, publication status, timestamps, and featured image support.

This model keeps the host URL canonical, gives every update a complete editorial lifecycle, works with familiar WordPress APIs, and avoids coupling the plugin to a particular theme or hosting platform.

## Highlights

- Host → container → entry parent/child architecture
- Block-editor workflow for individual updates
- Scheduled, live, and ended event states
- Automatic placement, dynamic block, and shortcode rendering
- Server-rendered initial output with progressive JavaScript enhancement
- Cursor-based REST pagination for stable polling and historical loading
- Generation-based object-cache invalidation
- Theme-overridable container and entry templates
- Registered metadata and granular WordPress capabilities
- `LiveBlogPosting` structured data on public host pages
- Documented hooks for notifications, CDN purges, alternate transports, author providers, advertising, and analytics
- No custom database tables and no required third-party services
- Abilities API integration, so agents, MCP clients, and automations can read coverage, post updates, and change the event status
- Optional AI-written event summaries through the WordPress AI Client
- Interactivity API reader, block bindings for the Site Editor, and native inspector fields on WordPress 7.2

## Requirements

- WordPress 6.6 or newer (tested up to 7.2). Abilities need 6.9, AI summaries need 7.0 with a connected AI provider, and inspector fields need 7.2; each is skipped on older versions.
- PHP 8.1 or newer
- A theme that renders post content through `the_content()` when using automatic placement

## Installation

### From GitHub

Clone the repository into the WordPress plugins directory and activate it:

```bash
cd wp-content/plugins
git clone https://github.com/alansmodic/blogging-live.git
wp plugin activate blogging-live
```

You can also download the repository as a ZIP, upload it through **Plugins → Add Plugin → Upload Plugin**, and activate **Blogging Live**.

### First Blogging Live

1. Edit a public post, page, or supported custom post type.
2. Select **Enable Blogging Live for this content** in the Blogging Live panel and save.
3. Choose **Manage Blogging Live** to set the event status, coverage dates, display order, and polling interval.
4. Choose **Add update** to create entries in the block editor. The update is already assigned to that Blogging Live; you can change it in the **Update details** panel.
5. Publish entries as coverage develops. Use **Pin this update** to keep an entry in the pinned section above the feed.

Updates must belong to a Blogging Live before they can be published; an update without one is saved as a draft.

Capabilities are granted to administrators and editors the first time the plugin loads on each site, so the plugin also works when it is loaded from code (as on WordPress VIP) or network-activated, where activation hooks do not run. Filter `blogging_live_capability_roles` to change the roles.

The feed is appended to enabled host content by default. Turn off automatic placement under **Blogging Live → Settings** when using the block or shortcode instead.

## Rendering and delivery

The first page of entries is rendered in PHP, so the feed remains readable and indexable without JavaScript. A script module built on the Interactivity API (`@blogging-live/view`) progressively adds:

- polling while the event status is `live`, and a slower status check while it is `scheduled`, so readers who opened the page early start receiving updates when the event goes live; polling stops when the event ends;
- a notification when newer entries are available;
- in-place updates when entries are edited, pinned, unpublished, or deleted;
- re-running scripts in newly inserted entries, so embeds initialize;
- pausing while the browser tab is hidden;
- on-demand loading of older entries;
- DOM events that integrations can observe.

The public delivery flow is deliberately layered:

```mermaid
flowchart LR
    A[Host request] --> B[Server-rendered feed]
    B --> C[Theme template]
    C --> D[Reader]
    D -->|polling| E[REST feed]
    E --> F[Entry repository]
    F --> G[WordPress posts and post meta]
```

### Placement options

Automatic placement is enabled by default. For explicit placement, insert the **Blogging Live** block or use a shortcode:

```text
[blogging-live]
[blogging-live id="123"]
[blogging-live post_id="456" show_header="false"]
```

A block or shortcode without a container ID resolves the Blogging Live attached to the current host post.

## REST API

```text
GET /wp-json/blogging-live/v1/blogging-lives/{id}
GET /wp-json/blogging-live/v1/blogging-lives/{id}/entries
GET /wp-json/blogging-live/v1/posts/{post_id}/blogging-live
```

Entry feed parameters:

- `per_page`: return 1–50 entries;
- `before`: return entries older than the supplied cursor;
- `after`: return entries newer than the supplied cursor;
- `since`: a GMT time (`Y-m-d H:i:s`) from a previous response's `server_time`; adds `updated` (entries edited since then) and `removed` (IDs of entries unpublished, moved, or deleted since then);
- `pinned`: return only pinned entries.

Responses also include the event `status`, its translated `status_label`, and `server_time`.

Cursors combine an entry's publication time and post ID. This avoids the gaps and duplicate results that offset pagination can produce while new entries are being published.

Feed responses contain normalized entry data and rendered HTML, allowing the default reader and alternative front ends to consume the same contract. Public responses receive short cache headers; private and draft Blogging Lives require an authenticated user who can edit the container and return `private, no-store`. Entry content is returned rendered only; raw block markup is not exposed.

The core `wp/v2` endpoints for containers and entries apply the same rule: a published entry is only visible to readers while its host post is published and has Blogging Live enabled, so updates prepared under an unpublished article stay private.

## Abilities

On WordPress 6.9 and newer, the plugin registers these abilities in the `blogging-live` category. They are available through `wp_get_ability()` and the REST API at `/wp-json/wp-abilities/v1/abilities/{name}/run`, to users who pass their permission checks. From 7.1, `get-blogging-live` is also public, which offers it to MCP and AI clients. The write abilities are not public by default; a site opts them in by setting `meta.public` with the `blogging_live_ability_args` filter.

| Ability | What it does | Required |
| --- | --- | --- |
| `blogging-live/get-blogging-live` | Event details, summary, and latest updates as plain text, by container or host post ID | Read access to the coverage |
| `blogging-live/add-entry` | Publishes an update, or saves a draft, from text or block markup | `publish_blogging_live_entries` (or `edit_blogging_live_entries` for drafts) and edit access to the container |
| `blogging-live/update-entry` | Edits an update's content, title, status, pinned, or key-event flag | Edit access to the update |
| `blogging-live/set-status` | Sets the event to scheduled, live, or ended | Edit access to the container |
| `blogging-live/generate-summary` | Writes a recap with the site's AI provider and returns it for review; saves it only when `save` is `true` (WordPress 7.0+, only when AI is available) | Edit access to the container |

Example, posting an update over REST:

```bash
curl -X POST https://example.com/wp-json/wp-abilities/v1/abilities/blogging-live/add-entry/run \
  -u editor:application-password \
  -H 'Content-Type: application/json' \
  -d '{"input":{"blogging_live_id":123,"content":"Polls have closed.","is_key_event":true}}'
```

## Summaries

A Blogging Live can have a short summary, shown under its title and output as `abstract` in the structured data. Editors can write it on the **Edit Blogging Live** screen. When the site has a connected AI provider (**Settings → Connectors**, WordPress 7.0+), **Generate with AI** drafts one from the key events, or the latest updates when none is marked, for the editor to review before saving.

## Block bindings

Two Block Bindings sources connect core blocks to coverage data in the Site Editor:

- `blogging-live/event` reads the current host post's Blogging Live: `title`, `status`, `status_label`, `summary`, `last_updated`, `coverage_start`, `coverage_end`, `url`;
- `blogging-live/entry` reads the current update: `title`, `authors`, `published`, `published_text`, `url`.

Dates are ISO 8601, so they can be bound to the Date block. Values are empty for coverage the visitor cannot see.

```html
<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"blogging-live/event","args":{"key":"status_label"}}}}} -->
<p></p>
<!-- /wp:paragraph -->
```

## Architecture

The plugin is composed as a small set of features coordinated by `BloggingLive\Plugin`:

| Area | Responsibility |
| --- | --- |
| `PostTypes` | Registers Blogging Live containers and update post types |
| `Metadata` | Registers host, container, and entry metadata |
| `Capabilities` | Installs and removes editorial capabilities |
| `Admin` | Adds classic-editor meta boxes, save handlers, and list-table columns |
| `Editor` | Adds block-editor sidebar panels and the REST fields they use |
| `Lifecycle` | Reacts to entry and host changes, updates timestamps, records removals, and invalidates caches |
| `EntryRepository` | Queries ordered entry feeds and manages cursors |
| `BloggingLiveRepository` | Resolves and creates host/container relationships |
| `Frontend` | Coordinates server rendering, automatic placement, and shortcodes |
| `Blocks` | Registers the dynamic Blogging Live block |
| `RestApi` | Exposes containers and cursor-paginated entries |
| `Cache` | Maintains generation-based object-cache keys |
| `Seo` | Outputs `LiveBlogPosting` JSON-LD for public coverage |
| `Abilities` | Registers Abilities API abilities for agents and automations |
| `Summary` | Stores event summaries and generates them with the WordPress AI Client |
| `EntityFields` | Registers inspector and Quick Edit fields on WordPress 7.2+ |
| `BlockBindings` | Registers the event and update Block Bindings sources |

Features depend on WordPress interfaces and explicit repositories rather than global publisher services. The result is a base plugin that can be adopted as-is or extended by a theme, companion plugin, CDN adapter, or real-time transport.

## Templates and styling

Copy either template into the active theme to override its markup:

```text
your-theme/blogging-live/blogging-live.php
your-theme/blogging-live/entry.php
```

Templates receive the normalized data used by the REST API. Interactivity API directives are added to the rendered container by class name, so an overridden container template keeps live updates as long as it keeps the `blogging-live`, `blogging-live__entries`, `blogging-live__new-updates`, `blogging-live__load-older`, `blogging-live__message`, and `blogging-live__status` classes and the container's `data-*` attributes. The entry template is also used for the pinned section; its `$data['context']` is `'pinned'` there and `'feed'` in the feed. Default CSS uses `blogging-live` and `blogging-live-entry` class prefixes so a theme can safely restyle the output.

## Extension points

Hooks are documented in [`docs/hooks.md`](docs/hooks.md). Common integration points include:

- alternate or multiple-author providers;
- advertisements or related links between updates;
- push notifications after publication;
- CDN and full-page-cache purging;
- WebSocket or server-sent-event transports;
- sports, election, or event-specific metadata;
- analytics attached to new-entry browser events.

The browser emits:

```text
blogging-live:entries-added
blogging-live:entries-updated
blogging-live:entries-removed
blogging-live:status-changed
blogging-live:error
```

Use `blogging_live_cache_invalidated` to connect edge-cache purging, and filter `blogging_live_schema` when another SEO system owns the page's structured data.

## Caching behavior

Entry queries use generation-based object-cache keys. Publishing, editing, unpublishing, or deleting an entry increments the parent container's generation once per change. New requests immediately move to a fresh cache namespace while old keys expire naturally.

When an entry changes, the host post's modified time is updated directly and its post cache is cleared, rather than re-saving the host. This avoids re-running content sanitization on the host and firing `save_post` integrations for every update. Disable it with the **Update the host post modified time** setting or the `blogging_live_touch_host_post` filter.

This keeps invalidation deterministic without requiring a particular persistent object cache, CDN, or hosting provider.

## Data retention

Deactivation preserves all settings and editorial content. Uninstall removes plugin settings and role capabilities but deliberately preserves host metadata, Blogging Live containers, and entries. Export or explicitly delete coverage before permanent removal when content retention is not desired.

## Initial release: 1.0.0

The first release establishes the complete base architecture:

- native host, container, and entry content model;
- editorial panels, event settings, capabilities, revisions, and block-editor entry support;
- server-rendered output with theme overrides;
- automatic placement, dynamic block, and shortcode;
- cursor-based REST endpoints and progressively enhanced polling;
- generation-based cache invalidation and extension hooks;
- `LiveBlogPosting` structured data;
- WordPress coding-standard configuration and data-model integration tests.

See [`CHANGELOG.md`](CHANGELOG.md) for the concise release history.

## Development

Install development dependencies and run the available checks:

```bash
composer install
composer lint
composer test
```

`composer lint` checks the WordPress, WordPress VIP (`WordPress-VIP-Go`), and PHP 8.1+ compatibility standards.

The PHPUnit suite expects the standard WordPress test library through `WP_TESTS_DIR`:

```bash
WP_TESTS_DIR=/path/to/wordpress-tests-lib composer test
```

With Docker, [`@wordpress/env`](https://www.npmjs.com/package/@wordpress/env) provides one:

```bash
npx @wordpress/env start
npx @wordpress/env run tests-cli --env-cwd=wp-content/plugins/blogging-live vendor/bin/phpunit
```

The plugin follows WordPress security conventions: registered and sanitized metadata, nonce-protected editorial saves, capability checks, escaped templates, and permission callbacks on REST routes.

## License

Blogging Live is licensed under GPL-2.0-or-later.
