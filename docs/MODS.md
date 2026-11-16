# BitBoard Mods

> **Status: infrastructure complete.** The mod manager supports action hooks, named theme
> variables, templates, public routes, public assets, mod settings, schema migrations, and the
> admin lifecycle. Mod-owned admin screens and login providers are planned next.

The first-party mod roadmap is:

1. Live AJAX chat on the index page for registered members.
2. External login providers such as Discord, with an authentication extension API.

## Goals

- Add optional features without growing the core.
- Keep the dependency-free model: plain PHP, no Composer, no build step.
- Let administrators install, create, enable, disable, configure, and delete mods.
- Load nothing from a disabled mod.
- Provide a small event API for common forum actions.
- Give first-party mods the routing, assets, settings, and schema support they need.
- Fail safely: a broken mod must not take down the forum.

## Non-goals for the current version

- Sandboxing or executing untrusted code safely.
- A mod marketplace, automatic updates, or remote installation.
- Mod-owned admin screens or navigation items.
- Hot reloading without a request.
- Automatic schema rollback when a mod is disabled or deleted.
- Filter hooks that rewrite core content or rendered pages.

Those can be added later once the lifecycle, security model, and event API are proven.

## Trust model

Mods are trusted PHP code. Once enabled, a mod runs with the same privileges as the
application: database credentials, filesystem access, sessions, and the ability to send email or
make outbound HTTP requests. Mod routes and migrations are trusted code too.

Therefore:

- Only administrators with settings access may install, create, enable, configure, or delete mods.
- The admin interface must show a clear warning that mods execute arbitrary PHP.
- A mod package is never trusted because it has a manifest. The manifest only describes it.
- Disabling a mod must prevent its code, routes, variables, and assets from being loaded or served.
- Deleting a mod removes its directory, settings, and schema bookkeeping.

There is no sandbox. Do not present this feature as safe for untrusted third-party code.

## Directory layout

Mods live outside the public theme tree, under the already-protected `app/` directory:

```text
app/mods/
  example/
    mod.json
    Mod.php
    README.md
    assets/
      chat.css
      chat.js
    templates/
      chat/
        widget.html
```

`app/mods/<slug>/` is the mod root. The `assets/` directory is served through a controlled
public route; no other mod file is web-accessible.

## Manifest

`mod.json`:

```json
{
    "name": "Example Mod",
    "slug": "example",
    "description": "A short description.",
    "version": "1.0.0",
    "author": "Your name",
    "contact": "https://example.com",
    "api": 1,
    "requires": {
        "core": "1.0",
        "php": "8.0"
    },
    "settings": [
        {
            "key": "client_id",
            "label": "Client ID",
            "type": "text",
            "default": ""
        },
        {
            "key": "client_secret",
            "label": "Client Secret",
            "type": "password",
            "default": ""
        }
    ]
}
```

Rules:

- `slug` must match the directory name and `^[a-z0-9][a-z0-9_-]{0,63}$`.
- `api` is the mod API version. Unsupported versions are rejected.
- `requires.core` and `requires.php` are checked before enabling.
- `settings` is optional. See [Settings](#settings).
- Unknown manifest keys are ignored for forward compatibility.
- Invalid JSON or a missing slug/name disables the mod and shows an admin error.

## Mod entry point

`Mod.php` returns a callable. The manager passes a context object for registering hooks, routes,
variables, settings, and migrations:

```php
<?php

use App\Classes\Database;
use App\Classes\Mods\ModContext;

return static function (ModContext $mod): void {
    $mod->migration(1, static function (Database $db): void {
        $db->Query('CREATE TABLE IF NOT EXISTS bit_mod_example_items (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(128) NOT NULL
        )');
    });

    $mod->route('ping', static function (array $context): array {
        return ['ok' => true, 'slug' => $context['slug']];
    });

    $mod->variable('footer_note', 'Powered by the example mod.');

    $mod->on('post.created', static function (array $event): void {
        // Send a webhook, write a log entry, or update mod-owned storage.
    });
};
```

Why a returned callable:

- No class-name or namespace convention to guess.
- Easy to validate that the entry file returns a callable.
- The mod cannot run code merely by being discovered; it runs only when enabled and booted.

## Events

The first version exposes action hooks only. They observe completed actions and cannot rewrite
core output.

| Event | Payload |
| --- | --- |
| `user.registered` | `user_id`, `username`, `email` |
| `thread.created` | `thread_id`, `user_id`, `forum_id`, `subforum_id`, `title`, `content`, `url` |
| `post.created` | `post_id`, `thread_id`, `user_id`, `content`, `url` |
| `thread.deleted` | `thread_id`, `user_id` |
| `post.deleted` | `post_id`, `thread_id`, `user_id` |
| `report.created` | `report_id`, `reporter_id`, `post_id`, `reason` |
| `report.resolved` | `report_id`, `resolver_id`, `status` |

Registration:

```php
$mod->on('thread.created', $callback, priority: 10);
```

- Lower priority runs first. The default is `10`.
- Listeners with the same priority run in registration order.
- Every listener is isolated in `try/catch`; an exception is logged and the remaining listeners
  still run.
- Event payloads are read-only arrays. Core data is never mutated through an event payload.
- Hook dispatch must be cheap when no listeners exist.

### Filters

The filter registry is available for additive core filters in a later API version. Version 1 does
not expose a core filter; use theme variables for output. A filter receives a value and returns the
new value. Filter output is treated as trusted mod HTML, so mods must escape user-provided data
before returning it.

Filter hooks that rewrite posts, threads, or complete pages are deliberately postponed.

## Theme variables

A mod can expose named values that themes place directly. Register them during boot with
`ModContext::variable()`:

```php
return static function (ModContext $mod): void {
    $mod->variable('widget', static function (array $context) use ($mod): string {
        return $mod->render('chat/widget');
    });

    $mod->variable('footer_note', 'Powered by the example mod.');
};
```

The placeholder is namespaced by the mod folder slug:

```text
{mod:example.widget}
{mod:example.footer_note}
```

- The first segment is the mod slug, so two mods cannot collide.
- Variable names must match `^[a-z][a-z0-9_]*$`.
- String values are trusted HTML. Callables may return a scalar and are resolved when a template
  containing the placeholder loads.
- String values are inserted after `{t:...}` resolution; use `Translator::Get()` or
  `ModContext::render()` when a variable needs translated text.
- A callable receives `template` and `theme` keys in its context array.
- A failing callable is logged and renders as an empty string.
- Unknown placeholders are left untouched so theme mistakes remain visible.

Themes decide where each value belongs. A chat mod no longer needs a single global index slot:
a theme that supports chat includes `{mod:chat.widget}`, and a theme that does not simply omits it.
The default theme ships without any mod placeholders.

## Routes

Mods can register public HTTP routes under the reserved `/mod/<slug>/` prefix:

```php
$mod->route('messages', static function (array $context): array {
    $rows = $context['database']
        ->Query('SELECT id, title FROM bit_mod_example_items ORDER BY id DESC LIMIT 20')
        ->FetchAll();

    return ['messages' => $rows];
});
```

The URL above is `/mod/example/messages`. Routes are registered during boot, so a disabled or
invalid mod has no reachable routes.

The handler receives:

| Key | Value |
| --- | --- |
| `slug` | The mod folder slug. |
| `database` | The active `Database` instance. |
| `data` | The forum settings/data object. |
| `segments` | Remaining URL segments after `/mod/<slug>/`. |
| `path` | The registered relative path. |

Handler return values:

- An array is sent as a JSON response.
- A string is sent as a plain-text response.
- `null` means the handler sent its own response (for example with `Response::Json()` or a
  redirect).

Handlers are trusted code and own their authentication and CSRF checks. Helpers are available:

```php
$mod->loggedIn();
$mod->userId();
$mod->csrf();
$mod->csrfValid();
```

Route paths are lowercase alphanumeric segments separated by `/`, for example `oauth/callback`.
The `assets` path is reserved for public assets.

## Public assets

Files under `app/mods/<slug>/assets/` are served at `/mod/<slug>/assets/<path>`.
`ModContext::asset()` builds the URL:

```php
$url = $mod->asset('chat.css');
// http://example.com/mod/chat/assets/chat.css
```

- Only the following extensions are served: CSS, JavaScript, JSON, images, fonts, source maps,
  and plain text.
- PHP, HTML, server configuration, hidden files, and path traversal are rejected.
- Assets are public and cache for one day with an ETag.
- Assets remain reachable on the login, offline, and banned pages so themes do not break.
- There is no directory listing.

A mod can include its stylesheet from a theme variable or template:

```php
return '<link rel="stylesheet" href="' . htmlspecialchars($mod->asset('chat.css'), ENT_QUOTES, 'UTF-8') . '">';
```

## Templates and UI

Mods may ship templates under `app/mods/<slug>/templates/`:

```text
templates/
  chat/
    widget.html
    message.html
```

`ModContext::render('chat/widget', $variables)` loads the template through the normal template
engine, resolves `{t:...}`, shared placeholders, and other mod variables, and escapes variables by
default. A mod can return the rendered HTML from a theme variable or an action hook.

Mod templates are not web-accessible. Use the assets route for CSS, JavaScript, and images.

This is enough for a live chat widget on the index page. It does not yet allow a mod to replace
core templates.

## Settings

Mods can declare settings in `mod.json` and read or write them at runtime. Settings are stored
outside the core settings table, in `app/storage/mods/<slug>.json`, and survive disabling the mod.

Supported field types:

| Type | Stored value |
| --- | --- |
| `text` | String |
| `password` | String |
| `url` | Valid URL string |
| `email` | Valid email string |
| `number` | Integer or float |
| `checkbox` | Boolean |
| `textarea` | String |
| `select` | One of the declared option values |

Field keys:

- `key`: lowercase letters, numbers, and underscores; must start with a letter.
- `label`: 1–80 characters.
- `type`: one of the types above.
- `default`: optional; must match the field type.
- `hint`: optional help text, up to 200 characters.
- `options`: required for `select`; an object of `value: label` pairs.

The admin **Mods** page renders a form for every mod that declares settings. A blank password
field keeps the existing secret. Settings are validated against the manifest before saving.

Runtime API:

```php
$clientId = $mod->setting('client_id', '');
$all = $mod->settings();
$mod->setSetting('client_id', 'new-value');
$mod->saveSettings(['client_id' => 'new-value']);
```

Settings values may be scalars, `null`, or nested arrays of JSON-compatible values. Invalid keys or
non-JSON values are rejected.

## Migrations

Mods own their schema. Register migrations during boot:

```php
use App\Classes\Database;

$mod->migration(1, static function (Database $db): void {
    $db->Query('CREATE TABLE IF NOT EXISTS bit_mod_example_items (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(128) NOT NULL
    )');
});

$mod->migration(2, static function (Database $db): void {
    $db->Query('ALTER TABLE bit_mod_example_items ADD COLUMN created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP');
});
```

- Migrations run after the mod entry callback returns successfully.
- Pending versions run in ascending order.
- Each version runs once; the highest applied version is stored in `mods.json`.
- `$mod->schemaVersion()` returns the highest applied version.
- Write idempotent migrations (`CREATE TABLE IF NOT EXISTS`, guarded `ALTER TABLE`) because a
  failed request can leave a migration pending for the next request.
- Disabling or deleting a mod does not roll back migrations or drop tables. Destructive cleanup is
  deliberately explicit.

## Login providers (future)

Discord, GitHub, and similar login providers need an authentication extension point, not just action
hooks. The planned API is:

- A `login.providers` filter that returns provider definitions.
- A provider contract for building the authorization URL and handling the callback.
- Mod-owned configuration stored through the settings API.
- State and PKCE handling owned by the provider mod.
- Callback routes registered through `ModContext::route()`.
- Account linking rules kept explicit so a provider cannot silently take over an existing account.

This is intentionally deferred until the first-party mods prove the route, asset, and settings APIs.

Filter hooks, stoppable events, and automatic page-output injection are deliberately postponed.
Themes opt in to mod output explicitly through named theme variables.

## Lifecycle

1. **Discover**: scan `app/mods/*/mod.json`, validate slugs, and cache manifests per request.
2. **Install**: accept a ZIP upload, extract into a new `app/mods/<slug>/` directory, validate
   paths and files, and remove the directory if validation fails. New mods start disabled.
3. **Create skeleton**: generate `mod.json`, `Mod.php`, and `README.md` from a template.
   The new mod starts disabled.
4. **Enable**: validate manifest, API version, core/PHP requirements, entry file, and path safety;
   then record the slug as enabled.
5. **Boot**: clear previous registrations, require `Mod.php`, register hooks/routes/variables, and
   apply pending migrations. Boot failures clear partial registrations and are recorded per mod.
6. **Disable**: remove the slug from enabled state. Its code, routes, variables, and assets stop
   loading on the next request. Settings and schema version are kept.
7. **Delete**: only when disabled. Remove the directory, settings file, error state, and schema
   bookkeeping. Database tables are not dropped.
8. **Upgrade**: replace files while disabled, revalidate, then enable again. Pending migrations run
   on the next boot.

State lives in `app/storage/mods.json`:

```json
{
    "enabled": ["example"],
    "errors": {
        "broken-mod": "Mod.php did not return a callable."
    },
    "schema": {
        "example": 2
    }
}
```

Use an atomic write and a lock so concurrent admin requests cannot corrupt the file. Core database
migrations are not required for the mod system itself.

## Loading order

Mods load after configuration, database migrations, settings, locale, timezone, and theme
resolution, but before request routing:

1. Database and core migrations.
2. Settings and runtime services.
3. Mod manager discovers manifests and boots enabled mods.
4. Hooks, routes, variables, and migrations are registered.
5. Request routing and page rendering.

Boot failures are logged and recorded in the mod error state. The mod is skipped; the forum
continues to render.

## Admin interface

The **Mods** page under the admin panel uses the existing settings permission:

- List installed mods with name, version, author, status, and last error.
- Install a ZIP.
- Create a starter mod.
- Enable or disable a mod.
- Configure declared mod settings.
- Delete a disabled mod.
- Show a persistent warning about arbitrary PHP execution.

All actions use CSRF tokens and POST requests. Filesystem operations follow the same path-safety
rules as the theme manager: canonical paths, no symlinks, no traversal, no executable server
configuration, and size/file-count limits.

## Security checklist

- [ ] `app/mods/` remains blocked by the existing `/app` web-server rule.
- [ ] Slug and path validation on every filesystem operation.
- [ ] ZIP extraction rejects traversal, symlinks, and server configuration files.
- [ ] Upload size and file-count limits.
- [ ] Manifest, API version, and requirement checks before enabling.
- [ ] Disabled mods are never required or booted.
- [ ] Disabled mods expose no routes, theme variables, or assets.
- [ ] Mod routes live under the reserved `/mod/<slug>/` prefix.
- [ ] Asset serving uses an extension allowlist, canonical paths, and no directory listing.
- [ ] Settings keys and field values are validated before writing.
- [ ] Migration versions are recorded only after a successful callback.
- [ ] Listener exceptions are logged without breaking the request.
- [ ] Mod errors are visible to administrators.
- [ ] Only administrators with settings access can manage mods.
- [ ] The admin UI states plainly that mods execute trusted PHP.

## Testing plan

- Manifest validation: missing fields, bad JSON, bad slug, unsupported API, invalid settings schema.
- Path safety: traversal, symlinks, nested directories, disallowed files, asset traversal.
- Lifecycle: install, create, enable, disable, delete, reinstall.
- Loading: disabled mod not loaded; enabled mod booted once; failed boot leaves no partial routes.
- Hooks: priority order, multiple listeners, exception isolation, payload shape.
- Theme variables: registration, collision rejection, callable context, unknown placeholders,
  failing callables.
- Routes: JSON/text responses, 404 for unknown paths, 404 for disabled mods, CSRF helpers.
- Assets: MIME types, caching, ETag, traversal rejection, disabled mod rejection.
- Settings: schema validation, defaults, save/reload, password keep-on-blank, invalid values.
- Migrations: ordering, once-only execution, failed migration retry, schema version persistence.
- State file: atomic updates, lock handling, corrupt file recovery.
- Admin UI: permissions, CSRF, flash messages, error states, settings forms.

## Decisions made for v1

1. Mod management uses the existing settings permission. A dedicated `MANAGING_MODS`
   permission can be added later.
2. Enabled state, boot errors, and schema versions live in `app/storage/mods.json`; a `bit_mods`
   table can replace it if the feature needs richer metadata.
3. Public assets are served through a controlled `/mod/<slug>/assets/` route with an extension
   allowlist instead of exposing the `app/mods/` tree.
4. Mod routes use the reserved `/mod/<slug>/` prefix, so they cannot collide with core pages.
5. Mod settings live in per-mod JSON files and are editable through a manifest-driven admin form.
6. Migrations are code-defined, versioned integers; there is no automatic rollback or uninstall.
7. Mod-provided admin pages, navigation items, and core filters remain planned for a later API
   version.
8. Package signatures and checksums are not implemented; administrators must review mod code.
