# BitBoard Mods

> **Status: v1 runtime implemented.** The mod manager supports action hooks, display filters,
> named theme variables, templates, public routes, public assets, mod settings, schema migrations,
> mod-owned admin pages and navigation, the admin lifecycle, and external login providers. The
> first-party chat mod ships in `app/mods/chat/` and the Discord, Google, and GitHub login
> providers in `app/mods/social-login/`. Bundled mods support both MySQL/MariaDB and SQLite.

The first-party mod roadmap is:

1. Live AJAX chat on the index page for registered members (implemented in `app/mods/chat/`).
2. External login providers such as Discord, with an authentication extension API (implemented in
   `app/mods/social-login/`).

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
- Hot reloading without a request.
- Automatic schema rollback when a mod is disabled or deleted.
- Filters that mutate stored content or replace complete pages.

Those can be added later once the lifecycle, security model, and event API are proven.

## Trust model

Mods are trusted PHP code. Once enabled, a mod runs with the same privileges as the
application: database credentials, filesystem access, sessions, and the ability to send email or
make outbound HTTP requests. Mod routes and migrations are trusted code too.

Therefore:

- Only administrators with the `MANAGING_MODS` permission may install, create, upgrade, enable,
  configure, or delete mods.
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
      admin/
        overview.html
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
        if ($db->Driver() === 'sqlite')
        {
            $db->Query('CREATE TABLE IF NOT EXISTS bit_mod_example_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT NOT NULL
            )');
            return;
        }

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

Action hooks observe completed actions and cannot rewrite core output. Display filters are
documented below.

| Event | Payload |
| --- | --- |
| `user.registered` | `user_id`, `username`, `email`, `provider` (provider sign-ups only) |
| `user.provider_linked` | `user_id`, `provider`, `provider_user_id` |
| `user.provider_unlinked` | `user_id`, `provider` |
| `user.login` | `user_id`, `username`, `email`, `provider` (provider logins only) |
| `user.logout` | `user_id`, `username` |
| `user.banned` | `ban_id`, `user_id`, `issued_by`, `reason`, `duration_days`, `expires_at` |
| `user.unbanned` | `ban_id`, `user_id`, `lifted_by` |
| `user.deleted` | `user_id`, `username` |
| `thread.created` | `thread_id`, `user_id`, `forum_id`, `subforum_id`, `title`, `content`, `url` |
| `thread.updated` | `thread_id`, `user_id`, `title`, `old_title`, `content`, `old_content`, `prefix_id` |
| `thread.deleted` | `thread_id`, `user_id` |
| `thread.pinned` | `thread_id`, `user_id`, `pinned` |
| `thread.locked` | `thread_id`, `user_id`, `locked` |
| `thread.moved` | `thread_id`, `user_id`, `forum_id`, `subforum_id`, `from_forum_id`, `from_subforum_id` |
| `post.created` | `post_id`, `thread_id`, `user_id`, `content`, `url` |
| `post.updated` | `post_id`, `thread_id`, `user_id`, `content`, `old_content` |
| `post.deleted` | `post_id`, `thread_id`, `user_id` |
| `attachment.uploaded` | `attachment_id`, `user_id`, `thread_id`, `post_id`, `name`, `mime`, `size` |
| `report.created` | `report_id`, `reporter_id`, `post_id`, `reason` |
| `report.resolved` | `report_id`, `resolver_id`, `status` |
| `settings.updated` | `user_id`, `group`, `settings` |
| `mod.settings.updated` | `slug`, `user_id`, `settings` |

Posts held for first-post approval fire `thread.created`, `post.created`, and
`attachment.uploaded` when staff approve them, with the author as `user_id`. Rejected posts fire
nothing.

`settings.updated` fires for the admin groups `general`, `branding`, `avatars`, `attachments`, `registration`,
`limits`, and `mail`. The SMTP password is never included.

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

Filters transform a value and return the replacement. Register one with `$mod->filter()`:

```php
$mod->filter('post.display', static function (mixed $value, array $context): string {
    $postID = (int) ($context['post_id'] ?? 0);

    return (string) $value . '<p class="example-note">Post #' . $postID . '</p>';
});
```

- Callbacks receive the current value and an optional context array.
- Lower priority runs first; the default is `10`.
- Every callback is isolated in `try/catch`; an exception is logged and the remaining filters
  still run.
- Filter output is trusted mod HTML. Escape user-provided data before returning it.
- A mod can apply another mod's filter with `$mod->applyFilter('name', $value, $context)`.

Values used in plain-text or attribute contexts are escaped by the core. Display filters such as
`post.display` and `footer.scripts` insert trusted HTML.

Core filters available in API version 1:

| Filter | Value | Context |
| --- | --- | --- |
| `thread.display` | Sanitized opener HTML after mention linking | `thread_id`, `user_id` |
| `post.display` | Sanitized reply HTML after mention linking | `post_id`, `thread_id`, `user_id` |
| `head.title` | Page title text | none |
| `head.meta` | Generated `<meta>` / `<link>` tags | none |
| `head.styles` | Page stylesheet HTML | none |
| `header.menu` | Main navigation HTML | none |
| `header.user_menu` | Signed-in account menu HTML | none |
| `footer.content` | Footer HTML | none |
| `footer.scripts` | Footer script HTML | none |
| `index.top` | Index page content above the forum list | none |
| `login.providers` | Array of login provider definitions | none |

Display filters run after core sanitization. They can add trusted markup but must not insert
untrusted user data without escaping it. Filters that mutate stored content are not provided.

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
| `method` | The current HTTP method, for example `GET` or `POST`. |

Handler return values:

- An array is sent as a JSON response.
- A string is sent as a plain-text response.
- `null` means the handler sent its own response (for example with `Response::Json()` or a
  redirect).

Handlers are trusted code and own their business logic. The route itself can declare common
access rules:

```php
$mod->route('messages', $handler, [
    'auth' => true,
    'permission' => Permissions::CREATING_POSTS,
    'methods' => ['GET', 'POST'],
    'json' => true,
    'csrf' => true,
]);
```

| Option | Meaning |
| --- | --- |
| `auth` | Require a signed-in member. |
| `permission` | Require a permission flag; implies `auth`. |
| `methods` | Allowed HTTP methods. Omit to allow any method. |
| `json` | Return JSON errors instead of a login redirect or themed error page. |
| `csrf` | Require a valid CSRF token on non-GET requests. |
| `login` | The route is part of a sign-in flow and stays reachable when the forum requires login. |

When a rule fails:

- `auth` without a session redirects to `/login`, or returns `401` JSON with `json`.
- `permission` without the flag renders the themed `403` page, or returns `403` JSON with `json`.
- `methods` returns a plain-text `405`, or JSON with `json`.
- `csrf` failure renders the themed `403` page, or returns `403` JSON with `json`.

Helpers available inside handlers:

```php
$mod->url('messages');          // /mod/example/messages
$mod->requireLogin();
$mod->requirePermission(Permissions::VIEWING_FORUM);
$mod->hasPermission(Permissions::VIEWING_FORUM);
$mod->method();                 // GET, POST, ...
$mod->isPost();
$mod->redirect($mod->url('messages'));
$mod->json(['ok' => true]);
$mod->text('Plain text');
$mod->csrf();
$mod->csrfValid();
```

`requireLogin()` redirects to the login page. `requirePermission()` throws `ForbiddenException`, so
the normal themed `403` page is used.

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

## Admin pages and navigation

Mods can register pages under the reserved admin extension route:

```text
/<admin-path>/ext/<slug>/<path>
```

`ModContext::adminPage()` registers a handler, and `ModContext::adminNav()` adds a sidebar entry:

```php
return static function (ModContext $mod): void {
    $mod->adminPage('', static function (array $context) use ($mod): string {
        return $mod->render('admin/overview');
    }, [
        'permission' => Permissions::MANAGING_MODS,
    ]);

    $mod->adminNav('Chat', '', 'ti-message', [
        'permission' => Permissions::MANAGING_MODS,
        'position' => 50,
    ]);
};
```

Admin pages always require `ADMIN_PANEL_ACCESS`; the `permission` option adds a stricter check.
`adminPage()` accepts the same `methods`, `json`, and `csrf` options as public routes. A handler may
return:

- a string or `Template` object for the admin panel content area
- an array for a JSON response
- `null` after sending its own response or redirecting

The handler context contains `slug`, `database`, `data`, `segments`, `path`, `method`, `admin_url`,
and `url` (the current admin page URL).

Navigation entries use Tabler icon classes such as `ti-message`. `position` orders mod entries
relative to each other; they are appended after the core admin sections. Labels are rendered as
plain text; use `Translator::Get()` during boot when a label needs translation. Use
`$mod->adminUrl()` to build links between mod admin pages.

```php
$mod->adminUrl('');          // /admin/ext/chat/
$mod->adminUrl('settings');  // /admin/ext/chat/settings
```

Admin page templates can use the classes from `themes/_admin/styles/admin.css` so they match the
panel. Render them with `$mod->render()` so translation and theme placeholders are resolved. Mod
admin pages are not listed or editable as front-end themes.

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
- `group`: optional `setting_groups` id used to organize the field on the settings page.

Manifests can declare optional `setting_groups` to split large settings forms into sections:

```json
"setting_groups": [
    {
        "id": "discord",
        "label": "Discord",
        "description": "OAuth2 application from the Discord Developer Portal.",
        "icon": "ti-brand-discord"
    }
]
```

Each group needs an `id` (lowercase letters, numbers, underscores) and `label` (1–80
characters); `description` (up to 200 characters) and an `icon` Tabler class (`ti-...`) are optional.
Settings without a `group` appear in a General section, and mods without `setting_groups` render a
single ungrouped section.

The admin **Mods** page links to a dedicated settings page for every mod that declares settings.
Grouped settings render as section cards with jump links, and a blank password field keeps the
existing secret while showing whether a value is already saved. Settings are validated against the
manifest before saving.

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
    if ($db->Driver() === 'sqlite')
    {
        $db->Query('CREATE TABLE IF NOT EXISTS bit_mod_example_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');
        return;
    }

    $db->Query('CREATE TABLE IF NOT EXISTS bit_mod_example_items (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(128) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    )');
});

$mod->migration(2, static function (Database $db): void {
    if (!$db->ColumnExists('bit_mod_example_items', 'note'))
        $db->Query("ALTER TABLE bit_mod_example_items ADD COLUMN note VARCHAR(255) NOT NULL DEFAULT ''");
});
```

- Migrations run after the mod entry callback returns successfully.
- Pending versions run in ascending order.
- Each version runs once; the highest applied version is stored in `mods.json`.
- `$mod->schemaVersion()` returns the highest applied version.
- Write idempotent migrations (`CREATE TABLE IF NOT EXISTS`, guarded `ALTER TABLE`) because a
  failed request can leave a migration pending for the next request.
- Mods must support both MySQL/MariaDB and SQLite. Branch on `$db->Driver()` (`mysql` or
  `sqlite`) for driver-specific DDL, use `Database::Upsert()` instead of
  `ON DUPLICATE KEY UPDATE`, bind UTC timestamps from
  `Timezone::StorageNow()`/`StorageTimestamp()` instead of `NOW()` or `INTERVAL`, and
  avoid `ON UPDATE CURRENT_TIMESTAMP`.
- Bundled first-party mods register their tables in `App\Classes\Schema` and create them through
  `Schema::CreateTable($db, $table)`. The chat mod's migrations 1 and 2 do this, and migration 3
  removes the implicit MySQL `ON UPDATE` attribute from existing installations. Third-party mods
  use guarded driver-aware SQL as shown above.
- Disabling or deleting a mod does not roll back migrations or drop tables. Destructive cleanup is
  deliberately explicit.

## Login providers

External sign-in (Discord, GitHub, Google, …) is split between the core and a provider mod:

- The **mod** owns the protocol: settings (client ID/secret), the authorization URL, `state` and
  PKCE, the callback route, the token exchange, and reading the external user.
- The **core** (`App\Classes\LoginProviders`) owns everything that touches accounts: the
  `bit_login_links` table, linking and unlinking, signing a member in, creating an account, and the
  buttons on the login, register, and account settings pages.

### OAuth2 providers

Most providers use the OAuth2 authorization code flow. `App\Classes\OAuthLogin::Register()`
implements it once (state, PKCE, token exchange, linking, sign-in, sign-up) and registers the
`login.providers` entry and the `login`, `connect`, `disconnect`, and `callback` routes. A provider
mod only describes the provider:

```php
OAuthLogin::Register($mod, [
    'id' => 'github',
    'name' => 'GitHub',
    'icon' => 'ti-brand-github',
    'color' => '#24292F',
    'authorize_url' => 'https://github.com/login/oauth/authorize',
    'token_url' => 'https://github.com/login/oauth/access_token',
    'scope' => 'read:user user:email',
    'authorize_params' => [],              // optional extra query parameters
    'user' => static function (callable $http, string $token): array {
        [$status, $user] = $http('GET', 'https://api.github.com/user', ['Authorization' => 'Bearer ' . $token]);
        // ...
        return ['id' => '...', 'username' => '...', 'display_name' => '...', 'email' => 'verified email or ""', 'avatar' => 'optional HTTPS avatar URL'];
    },
]);
```

The provider `username` (handle) is used as the forum username candidate before the display
name. During sign-up, an optional `avatar` HTTPS URL is downloaded and stored using the forum's
avatar settings (enabled uploads, size, formats, and dimensions); download or validation failures
simply keep the default avatar. The email must be one the provider has verified, or `""`.

The mod's `mod.json` declares the settings `client_id`, `client_secret`, `redirect_uri`, and
`allow_signup`, and the routes are `/mod/<slug>/login`, `/mod/<slug>/callback`, and so on.

One mod can host several providers by passing `'namespace' => 'discord'`: the settings become
`discord_client_id`, `discord_client_secret`, `discord_redirect_uri`, and `discord_allow_signup`,
and the routes move under `/mod/<slug>/discord/`. The bundled `social-login` mod works this way:
each file in `app/mods/social-login/providers/` returns one provider definition.
Providers that do not use OAuth2 can use the lower-level API below.

### Registering a provider manually

Return a definition from the `login.providers` filter. Only providers that are ready (for example,
configured) should add themselves:

```php
$mod->filter('login.providers', static function (mixed $providers) use ($mod): array {
    $providers = is_array($providers) ? $providers : [];
    $providers[] = [
        'id' => 'discord',                    // lowercase, 1–32 chars: a-z 0-9 _ -
        'name' => 'Discord',
        'icon' => 'ti-brand-discord',         // Tabler icon class
        'color' => '#5865F2',                 // optional button color
        'login_url' => $mod->url('login'),    // guests: starts sign-in/sign-up
        'link_url' => $mod->url('connect'),   // signed-in members: starts linking
        'unlink_url' => $mod->url('disconnect'), // POST target with csrf_token
    ];

    return $providers;
});
```

The core renders `{login_providers}` on the login and register pages and `{connected_accounts}` on
the account settings page. Themes that override those templates should keep the placeholders.

Register sign-in routes with the `login` option so they work when the forum requires login:

```php
$mod->route('login', $start, ['methods' => ['GET'], 'login' => true]);
$mod->route('callback', $callback, ['methods' => ['GET'], 'login' => true]);
$mod->route('connect', $link, ['methods' => ['GET'], 'auth' => true]);
$mod->route('disconnect', $unlink, ['methods' => ['POST'], 'auth' => true, 'csrf' => true]);
```

### Account API

| Helper | Purpose |
| --- | --- |
| `$mod->providerUser($provider, $externalId)` | Linked account ID, or `0`. |
| `$mod->providerLinks($userId)` | The member's links, keyed by provider ID. |
| `$mod->linkProvider($provider, $externalId, $userId, $displayName)` | Link an identity to an account. |
| `$mod->unlinkProvider($provider, $userId)` | Remove a link. |
| `$mod->loginWithProvider($userId, $provider)` | Sign a linked member in. Members with two-factor authentication are redirected to the code page instead, and the call does not return. |
| `$mod->registerWithProvider($data, $provider, $externalId, $username, $email, $displayName, $avatarUrl = '')` | Create, verify, and link a new account; optionally imports an HTTPS avatar URL; returns its ID. |
| `$mod->notice($page, $message, $success)` | One-time notice on `login`, `register`, or `account` (settings). |

Refusals throw `App\Classes\LoginProviderException` with a translated, user-safe message.
`notice()` saves and closes the session, so call it last, right before redirecting.

### Account linking rules

- An identity is linked to an account only by `linkProvider()` (an explicit "Connect" by the
  signed-in member) or by `registerWithProvider()` when it creates a new account.
- A matching email address never signs anyone in. If the provider's email already belongs to an
  account, sign-up is refused and the member is told to sign in with their password and connect the
  provider from account settings.
- One identity belongs to at most one account, and an account has at most one identity per
  provider.
- Sign-up requires open registration, an email address the provider has verified, the email domain
  policy, and the per-IP registration limit. The new account is created verified, with an unusable
  random password; the member can set a password in account settings.
- `loginWithProvider()` refuses system accounts and unverified email addresses. Bans apply on the
  next request, exactly like password sign-ins.
- Members with two-factor authentication still enter their code; `user.login` fires after it.
- Links are removed when an account is deleted.

Stored-content filters, stoppable events, and automatic page-output injection are deliberately
postponed. Display filters and named theme variables are the supported output hooks.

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
8. **Upgrade**: re-upload the ZIP from the admin page while the mod is disabled, or replace files
   manually, then revalidate and enable again. The ZIP's top-level folder or manifest slug must
   match the installed mod. Settings and the recorded schema version are preserved. Pending
   migrations run on the next boot.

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

State writes use a temporary file, an atomic rename, and an exclusive `mods.json.lock` file so
concurrent administrator actions do not lose updates. Core database migrations are not required for
the mod system itself.

Run `php tools/bitboard.php mods` to list installed mods, their enabled state, and manifest or boot
errors without executing mod code.

## Loading order

Mods load after configuration, database migrations, settings, locale, timezone, and theme
resolution, but before request routing:

1. Database and core migrations.
2. Settings and runtime services.
3. Mod manager discovers manifests and boots enabled mods.
4. Hooks, routes, variables, and migrations are registered.
5. Request routing and page rendering.

Boot failures are logged and recorded in the mod error state. The mod is skipped; the forum
continues to render. API requests boot enabled mods after the database connection and locale are
ready, so hooks fire for API-originated actions such as settings updates.

## Admin interface

The **Mods** page under the admin panel uses the dedicated `MANAGING_MODS` permission:

- List installed mods with name, version, author, status, and last error.
- Install a ZIP.
- Create a starter mod.
- Upgrade a disabled mod from a ZIP while keeping its settings and schema version.
- Enable or disable a mod.
- Configure declared mod settings.
- Delete a disabled mod.
- Show a persistent warning about arbitrary PHP execution.

Mod-owned admin pages appear under the reserved `ext/<slug>/` namespace and can add their own
sidebar entries. Their handlers still run under the normal admin authentication check.

All actions use CSRF tokens and POST requests. Filesystem operations follow the same path-safety
rules as the theme manager: canonical paths, no symlinks, no traversal, no executable server
configuration, and size/file-count limits.

## Security checklist

- [x] `app/mods/` remains blocked by the existing `/app` web-server rule.
- [x] Slug and path validation on every filesystem operation.
- [x] ZIP extraction rejects traversal, symlinks, and server configuration files.
- [x] Upload size and file-count limits.
- [x] Manifest, API version, and requirement checks before enabling.
- [x] Disabled mods are never required or booted.
- [x] Disabled mods expose no routes, theme variables, or assets.
- [x] Mod routes live under the reserved `/mod/<slug>/` prefix.
- [x] Mod admin pages live under the reserved `ext/<slug>/` admin namespace.
- [x] Admin nav entries respect their declared permission.
- [x] Mod install, upgrade, enable, disable, delete, and settings actions are audited.
- [x] Asset serving uses an extension allowlist, canonical paths, and no directory listing.
- [x] Settings keys and field values are validated before writing.
- [x] Migration versions are recorded only after a successful callback.
- [x] Listener exceptions are logged without breaking the request.
- [x] Mod errors are visible to administrators.
- [x] Only administrators with the `MANAGING_MODS` permission can manage mods.
- [x] The admin UI states plainly that mods execute trusted PHP.

## Testing plan

Run the dependency-free API checks with `php tests/mods_api.php`. The items below still require
manual or database-backed verification.

- Manifest validation: missing fields, bad JSON, bad slug, unsupported API, invalid settings schema.
- Path safety: traversal, symlinks, nested directories, disallowed files, asset traversal.
- Lifecycle: install, create, enable, disable, delete, reinstall, upgrade.
- Loading: disabled mod not loaded; enabled mod booted once; failed boot leaves no partial routes.
- Hooks: priority order, multiple listeners, exception isolation, payload shape.
- Filters: priority order, context, exception isolation, display filter output.
- Theme variables: registration, collision rejection, callable context, unknown placeholders,
  failing callables.
- Routes: JSON/text responses, 404 for unknown paths, 404 for disabled mods, auth/permission/
  method/CSRF options, route URL helper.
- Admin pages: auth, permission, unknown routes, JSON responses, nav visibility, active state,
  admin URL helper.
- Assets: MIME types, caching, ETag, traversal rejection, disabled mod rejection.
- Settings: schema validation, defaults, save/reload, password keep-on-blank, invalid values.
- Migrations: ordering, once-only execution, failed migration retry, schema version persistence.
- State file: atomic updates, lock handling, corrupt file recovery.
- Admin UI: permissions, CSRF, flash messages, error states, settings forms.

## Decisions made for v1

1. Mod management uses the dedicated `MANAGING_MODS` permission. Existing ranks that already had
   `MANAGING_SETTINGS` receive it through migration 19.
2. Enabled state, boot errors, and schema versions live in `app/storage/mods.json`; a `bit_mods`
   table can replace it if the feature needs richer metadata.
3. Public assets are served through a controlled `/mod/<slug>/assets/` route with an extension
   allowlist instead of exposing the `app/mods/` tree.
4. Mod routes use the reserved `/mod/<slug>/` prefix, so they cannot collide with core pages.
5. Mod settings live in per-mod JSON files and are editable through a manifest-driven admin form.
6. Migrations are code-defined, versioned integers; there is no automatic rollback or uninstall.
7. Display filters, route middleware, and mod-owned admin pages/navigation ship in v1. Admin pages
   use the reserved `ext/<slug>/` namespace inside the configured admin path.
8. Package signatures and checksums are not implemented; administrators must review mod code.
