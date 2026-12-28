<?php

declare(strict_types=1);

namespace App\Classes\Mods;

use App\Classes\Database;
use App\Classes\ForbiddenException;
use App\Classes\Log;
use App\Classes\Permissions;
use App\Classes\Request;
use App\Classes\Response;
use App\Classes\SessionManager;
use App\Classes\Template;
use App\Classes\Translator;
use App\Classes\UrlManager;
use RuntimeException;
use Throwable;

/**
 * Discovers, validates, boots, and dispatches mod hooks.
 *
 * Mods are trusted PHP. Disabled mods are never required.
 */
final class ModManager
{
    public const API_VERSION = 1;
    public const CORE_VERSION = '1.0.0';
    public const ADMIN_NAMESPACE = 'ext';

    private const SETTINGS_TYPES = [
        'text', 'password', 'url', 'email', 'number', 'checkbox', 'textarea', 'select',
    ];

    private const ASSET_EXTENSIONS = [
        'css', 'js', 'mjs', 'json', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'ico',
        'woff', 'woff2', 'ttf', 'otf', 'map', 'txt',
    ];

    private const ROUTE_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'];

    private const ASSET_TYPES = [
        'css' => 'text/css; charset=UTF-8',
        'js' => 'text/javascript; charset=UTF-8',
        'mjs' => 'text/javascript; charset=UTF-8',
        'json' => 'application/json; charset=UTF-8',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'map' => 'application/json; charset=UTF-8',
        'txt' => 'text/plain; charset=UTF-8',
    ];

    private const MANIFEST_FIELDS = [
        'name' => '',
        'slug' => '',
        'desc' => '',
        'version' => '',
        'author' => '',
        'contact' => '',
        'api' => 0,
        'requires' => [],
        'settings' => [],
        'setting_groups' => [],
    ];

    /** @var array<string, array{0: array, 1: string}> */
    private static array $manifestCache = [];

    /** @var array<string, array<int, array{slug: string, priority: int, sequence: int, callback: callable}>> */
    private static array $listeners = [];

    /** @var array<string, array<int, array{slug: string, priority: int, sequence: int, callback: callable}>> */
    private static array $filters = [];

    /**
     * Theme variables registered by mods, keyed by "<slug>.<name>".
     *
     * @var array<string, array{slug: string, value: string|callable, callable: bool}>
     */
    private static array $themeVariables = [];

    /**
     * Theme variables currently being resolved, used to stop recursive mod
     * templates from calling themselves forever.
     *
     * @var array<string, true>
     */
    private static array $resolvingVariables = [];

    /**
     * Public HTTP routes, keyed by slug and then by relative path.
     *
     * @var array<string, array<string, array{handler: callable, options: array{auth: bool, permission: int, methods: array<int, string>, json: bool, csrf: bool}}>>
     */
    private static array $routes = [];

    /**
     * Admin routes, keyed by slug and then by relative path.
     *
     * @var array<string, array<string, array{handler: callable, options: array{auth: bool, permission: int, methods: array<int, string>, json: bool, csrf: bool}}>>
     */
    private static array $adminRoutes = [];

    /**
     * Admin sidebar entries registered by mods.
     *
     * @var array<string, array<int, array{slug: string, label: string, path: string, icon: string, permission: int, position: int, sequence: int}>>
     */
    private static array $adminNav = [];

    /**
     * Migrations registered during the current boot, keyed by slug.
     *
     * @var array<string, array<int, array{version: int, callback: callable}>>
     */
    private static array $migrations = [];

    private static int $sequence = 0;

    public static function Directory(): string
    {
        return dirname(__DIR__, 2) . '/mods';
    }

    public static function StateFile(): string
    {
        return dirname(__DIR__, 2) . '/storage/mods.json';
    }

    public static function SettingsFile(string $slug): string
    {
        if (!self::IsValidSlug($slug))
            throw new RuntimeException('Invalid mod slug for settings: ' . $slug);

        return dirname(__DIR__, 2) . '/storage/mods/' . $slug . '.json';
    }

    public static function IsValidSlug(string $slug): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $slug) === 1;
    }

    /**
     * Drop a cached manifest after a mod directory is replaced.
     */
    public static function ForgetManifest(string $slug): void
    {
        if (self::IsValidSlug($slug))
            unset(self::$manifestCache[$slug]);
    }

    public static function Exists(string $slug): bool
    {
        return self::IsValidSlug($slug) && is_dir(self::ModDirectory($slug));
    }

    public static function ModDirectory(string $slug): string
    {
        return self::Directory() . '/' . $slug;
    }

    /**
     * @return array{slug: string, name: string, desc: string, version: string, author: string, contact: string, api: int, requires: array, settings: array, setting_groups: array, enabled: bool, valid: bool, error: string, last_error: string}
     */
    public static function Inspect(string $slug): array
    {
        [$metadata, $manifestError] = self::ReadManifest($slug);
        $error = $manifestError;
        $valid = true;

        if (!self::Exists($slug))
        {
            $valid = false;
            $error = $error !== '' ? $error : Translator::Get('admin.mods.messages.directory_missing');
        }
        elseif ($manifestError !== '')
        {
            $valid = false;
        }
        elseif ($metadata['name'] === '')
        {
            $valid = false;
            $error = Translator::Get('admin.mods.messages.name_required');
        }
        elseif ($metadata['slug'] !== '' && $metadata['slug'] !== $slug)
        {
            $valid = false;
            $error = Translator::Get('admin.mods.messages.slug_mismatch');
        }
        elseif ($metadata['api'] !== self::API_VERSION)
        {
            $valid = false;
            $error = Translator::Get('admin.mods.messages.api_unsupported');
        }
        elseif (!is_file(self::ModDirectory($slug) . '/Mod.php'))
        {
            $valid = false;
            $error = Translator::Get('admin.mods.messages.entry_missing');
        }
        elseif (self::HasBom(self::ModDirectory($slug) . '/Mod.php'))
        {
            $valid = false;
            $error = Translator::Get('admin.mods.messages.entry_bom');
        }
        else
        {
            $php = (string) ($metadata['requires']['php'] ?? '');

            if ($php !== '' && version_compare(PHP_VERSION, $php, '<'))
            {
                $valid = false;
                $error = Translator::Get('admin.mods.messages.requires_php', ['version' => $php]);
            }

            $core = (string) ($metadata['requires']['core'] ?? '');

            if ($core !== '' && version_compare(self::CORE_VERSION, $core, '<'))
            {
                $valid = false;
                $error = Translator::Get('admin.mods.messages.requires_core', ['version' => $core]);
            }
        }

        return [
            'slug' => $slug,
            'name' => $metadata['name'] !== '' ? $metadata['name'] : ucfirst($slug),
            'desc' => $metadata['desc'],
            'version' => $metadata['version'],
            'author' => $metadata['author'],
            'contact' => $metadata['contact'],
            'api' => $metadata['api'],
            'requires' => $metadata['requires'],
            'settings' => $metadata['settings'],
            'setting_groups' => $metadata['setting_groups'],
            'enabled' => self::IsEnabled($slug),
            'valid' => $valid,
            'error' => $valid ? '' : $error,
            'last_error' => (string) (self::ReadState()['errors'][$slug] ?? ''),
        ];
    }

    /**
     * @return array<int, array{slug: string, name: string, desc: string, version: string, author: string, contact: string, api: int, requires: array, settings: array, setting_groups: array, enabled: bool, valid: bool, error: string, last_error: string}>
     */
    public static function ListMods(): array
    {
        $mods = [];
        $directories = glob(self::Directory() . '/*', GLOB_ONLYDIR) ?: [];

        foreach ($directories as $directory)
        {
            $slug = basename($directory);

            if (self::IsValidSlug($slug))
                $mods[] = self::Inspect($slug);
        }

        usort($mods, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $mods;
    }

    public static function IsEnabled(string $slug): bool
    {
        return in_array($slug, self::ReadState()['enabled'], true);
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public static function SetEnabled(string $slug, bool $enabled): array
    {
        if (!self::Exists($slug))
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.not_found')];

        if ($enabled)
        {
            $inspection = self::Inspect($slug);

            if (!$inspection['valid'])
                return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.enable_failed', ['error' => $inspection['error']])];
        }

        $result = self::WithStateLock(static function () use ($slug, $enabled): array {
            $state = self::ReadState();
            $state['enabled'] = array_values(array_filter(
                $state['enabled'],
                static fn (string $value): bool => $value !== $slug
            ));

            if ($enabled)
                $state['enabled'][] = $slug;

            unset($state['errors'][$slug]);

            if (!self::WriteState($state))
                return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.state_write_failed')];

            return ['ok' => true, 'message' => $enabled ? Translator::Get('admin.mods.messages.enabled') : Translator::Get('admin.mods.messages.disabled')];
        });

        return is_array($result) ? $result : ['ok' => false, 'message' => Translator::Get('admin.mods.messages.state_lock_failed')];
    }

    /**
     * Boot every enabled mod. Failures are logged and recorded per mod.
     */
    public static function Boot(Database $database): void
    {
        foreach (self::ReadState()['enabled'] as $slug)
        {
            self::ClearRegistrations($slug);

            // A mod folder removed from disk (deleted by hand or replaced in an
            // update) leaves a stale entry that the admin page cannot disable.
            if (!self::Exists($slug))
            {
                self::MutateState(static function (array &$state) use ($slug): void {
                    $state['enabled'] = array_values(array_filter(
                        $state['enabled'],
                        static fn (string $value): bool => $value !== $slug
                    ));
                    unset($state['errors'][$slug]);
                });
                Log::Warning('BitBoard mod disabled because its folder is missing: ' . $slug);
                continue;
            }

            $inspection = self::Inspect($slug);

            if (!$inspection['valid'])
            {
                self::RecordError($slug, $inspection['error']);
                continue;
            }

            try
            {
                $entry = self::ModDirectory($slug) . '/Mod.php';
                $code = @file_get_contents($entry);

                if ($code === false)
                    throw new RuntimeException('Unable to read Mod.php.');

                if (str_starts_with($code, "\xEF\xBB\xBF"))
                    throw new RuntimeException('Mod.php must not start with a UTF-8 BOM.');

                // Catch syntax errors before requiring the file. Compile-time
                // fatals cannot be caught by the caller once require runs.
                token_get_all($code, TOKEN_PARSE);

                $callback = require $entry;

                if (!is_callable($callback))
                    throw new RuntimeException('Mod.php must return a callable.');

                $callback(new ModContext($database, $slug, $inspection));
                self::ApplyMigrations($slug, $database);
                self::ClearError($slug);
            }
            catch (Throwable $e)
            {
                self::ClearRegistrations($slug);
                Log::Exception($e, 'BitBoard mod boot failed: ' . $slug);
                self::RecordError($slug, $e->getMessage());
            }
        }
    }

    /**
     * Run every listener registered for an event.
     *
     * Listeners are isolated: one failing callback is logged and the rest
     * still run. The payload is passed by value, so a listener cannot mutate
     * core state through the event array.
     *
     * @param array<string, mixed> $payload
     */
    public static function Dispatch(string $event, array $payload = []): void
    {
        if (!isset(self::$listeners[$event]))
            return;

        foreach (self::Sorted(self::$listeners[$event]) as $listener)
        {
            try
            {
                ($listener['callback'])($payload);
            }
            catch (Throwable $e)
            {
                Log::Exception($e, 'BitBoard mod event failed: ' . $event . ' (' . $listener['slug'] . ')');
            }
        }
    }

    public static function Listen(string $slug, string $event, callable $callback, int $priority = 10): void
    {
        if (preg_match('/^[a-z0-9_.-]+$/', $event) !== 1)
            throw new RuntimeException('Invalid mod event name: ' . $event);

        self::$listeners[$event][] = [
            'slug' => $slug,
            'priority' => $priority,
            'sequence' => self::$sequence++,
            'callback' => $callback,
        ];
    }

    /**
     * Apply every filter registered for a name.
     *
     * Each callback receives the current value plus an optional context array
     * and returns the replacement value. Throwing callbacks are logged and
     * skipped so one broken mod cannot break the page.
     *
     * @param array<string, mixed> $context
     */
    public static function ApplyFilter(string $filter, mixed $value, array $context = []): mixed
    {
        if (!isset(self::$filters[$filter]))
            return $value;

        foreach (self::Sorted(self::$filters[$filter]) as $listener)
        {
            try
            {
                $value = ($listener['callback'])($value, $context);
            }
            catch (Throwable $e)
            {
                Log::Exception($e, 'BitBoard mod filter failed: ' . $filter . ' (' . $listener['slug'] . ')');
            }
        }

        return $value;
    }

    public static function AddFilter(string $slug, string $filter, callable $callback, int $priority = 10): void
    {
        if (preg_match('/^[a-z0-9_.-]+$/', $filter) !== 1)
            throw new RuntimeException('Invalid mod filter name: ' . $filter);

        self::$filters[$filter][] = [
            'slug' => $slug,
            'priority' => $priority,
            'sequence' => self::$sequence++,
            'callback' => $callback,
        ];
    }

    /**
     * Register a public route at /mod/<slug>/<path>.
     *
     * The handler receives a context array and may return an array (JSON), a
     * string (plain text), or null after sending its own response.
     *
     * Supported options:
     * - auth: require a signed-in member
     * - permission: require a permission flag (implies auth)
     * - methods: array of allowed HTTP methods
     * - json: return JSON errors instead of redirects/themed pages
     * - csrf: require a valid CSRF token for non-GET requests
     *
     * @param array{auth?: bool, permission?: int, methods?: array<int, string>, json?: bool, csrf?: bool, login?: bool} $options
     */
    public static function AddRoute(string $slug, string $path, callable $handler, array $options = []): void
    {
        if (!self::IsValidSlug($slug))
            throw new RuntimeException('Invalid mod slug for route: ' . $slug);

        $path = trim(str_replace('\\', '/', $path), '/');

        if (strlen($path) > 128)
            throw new RuntimeException('Mod route is too long.');

        if ($path !== '' && preg_match('#^[a-z0-9][a-z0-9_/-]*$#', $path) !== 1)
            throw new RuntimeException('Invalid mod route: ' . $path);

        if ($path === 'assets' || str_starts_with($path, 'assets/'))
            throw new RuntimeException('The "assets" route path is reserved.');

        if ($path !== '')
        {
            foreach (explode('/', $path) as $segment)
            {
                if ($segment === '' || $segment === '.' || $segment === '..')
                    throw new RuntimeException('Invalid mod route: ' . $path);
            }
        }

        if (isset(self::$routes[$slug][$path]))
            throw new RuntimeException('Mod route already registered: ' . $path);

        self::$routes[$slug][$path] = [
            'handler' => $handler,
            'options' => self::NormalizeRouteOptions($options),
        ];
    }

    /**
     * Build a public URL for a mod route.
     */
    public static function RouteUrl(string $slug, string $path = ''): string
    {
        if (!self::IsValidSlug($slug))
            throw new RuntimeException('Invalid mod slug for route: ' . $slug);

        $base = UrlManager::GetPath() . 'mod/' . rawurlencode($slug) . '/';
        $path = trim(str_replace('\\', '/', $path), '/');

        if ($path === '')
            return $base;

        if (strlen($path) > 128 || preg_match('#^[a-z0-9][a-z0-9_/-]*$#', $path) !== 1)
            throw new RuntimeException('Invalid mod route: ' . $path);

        if ($path === 'assets' || str_starts_with($path, 'assets/'))
            throw new RuntimeException('The "assets" route path is reserved.');

        $segments = explode('/', $path);

        foreach ($segments as $segment)
        {
            if ($segment === '' || $segment === '.' || $segment === '..')
                throw new RuntimeException('Invalid mod route: ' . $path);
        }

        return $base . implode('/', array_map('rawurlencode', $segments));
    }

    /**
     * Register an admin page under /<admin>/ext/<slug>/<path>.
     *
     * Admin authentication is enforced by AdminPage. The permission, methods,
     * json, and csrf options behave like public route options.
     *
     * @param array{auth?: bool, permission?: int, methods?: array<int, string>, json?: bool, csrf?: bool} $options
     */
    public static function AddAdminRoute(string $slug, string $path, callable $handler, array $options = []): void
    {
        if (!self::IsValidSlug($slug))
            throw new RuntimeException('Invalid mod slug for admin route: ' . $slug);

        $path = self::NormalizeAdminRoutePath($path);

        if (isset(self::$adminRoutes[$slug][$path]))
            throw new RuntimeException('Mod admin route already registered: ' . $path);

        self::$adminRoutes[$slug][$path] = [
            'handler' => $handler,
            'options' => self::NormalizeRouteOptions($options),
        ];
    }

    /**
     * Build an admin URL for a mod page.
     */
    public static function AdminRouteUrl(string $slug, string $path, string $adminPath): string
    {
        if (!self::IsValidSlug($slug))
            throw new RuntimeException('Invalid mod slug for admin route: ' . $slug);

        $path = self::NormalizeAdminRoutePath($path);
        $adminPath = trim($adminPath, '/');

        if ($adminPath === '')
            $adminPath = 'admin';

        $base = UrlManager::GetPath() . rawurlencode($adminPath) . '/' . self::ADMIN_NAMESPACE . '/' . rawurlencode($slug) . '/';

        if ($path === '')
            return $base;

        return $base . implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * Register an admin sidebar entry.
     *
     * @param array{permission?: int, position?: int} $options
     */
    public static function AddAdminNav(
        string $slug,
        string $label,
        string $path = '',
        string $icon = 'ti-puzzle',
        array $options = []
    ): void {
        if (!self::IsValidSlug($slug))
            throw new RuntimeException('Invalid mod slug for admin nav: ' . $slug);

        $label = trim($label);

        if ($label === '' || self::Length($label) > 64)
            throw new RuntimeException('Admin nav labels must be between 1 and 64 characters.');

        $path = self::NormalizeAdminRoutePath($path);
        $icon = trim($icon);

        if ($icon === '')
            $icon = 'ti-puzzle';

        if (preg_match('/^ti-[a-z0-9-]+$/', $icon) !== 1)
            throw new RuntimeException('Invalid admin nav icon class.');

        $permission = 0;
        $position = 100;

        foreach ($options as $key => $value)
        {
            if ($key === 'permission')
            {
                if (!is_int($value) || $value < 0)
                    throw new RuntimeException('Admin nav permission must be a non-negative integer.');

                $permission = $value;
                continue;
            }

            if ($key === 'position')
            {
                if (!is_int($value) || $value < 0 || $value > 9999)
                    throw new RuntimeException('Admin nav position must be between 0 and 9999.');

                $position = $value;
                continue;
            }

            throw new RuntimeException('Unknown mod admin nav option: ' . (string) $key);
        }

        foreach (self::$adminNav[$slug] ?? [] as $entry)
        {
            if ($entry['path'] === $path)
                throw new RuntimeException('Mod admin nav already registered: ' . $path);
        }

        self::$adminNav[$slug][] = [
            'slug' => $slug,
            'label' => $label,
            'path' => $path,
            'icon' => $icon,
            'permission' => $permission,
            'position' => $position,
            'sequence' => self::$sequence++,
        ];
    }

    /**
     * @return array<int, array{slug: string, label: string, path: string, icon: string, permission: int, position: int, sequence: int}>
     */
    public static function AdminNavItems(): array
    {
        $items = [];
        $errors = self::ReadState()['errors'];

        foreach (self::$adminNav as $slug => $entries)
        {
            if (!self::Exists($slug) || !self::IsEnabled($slug) || isset($errors[$slug]))
                continue;

            foreach ($entries as $entry)
                $items[] = $entry;
        }

        usort($items, static function (array $a, array $b): int {
            return $a['position'] <=> $b['position'] ?: $a['sequence'] <=> $b['sequence'];
        });

        return $items;
    }

    /**
     * Dispatch an admin route. Returns null when no route matches.
     */
    public static function DispatchAdminRoute(
        string $slug,
        string $path,
        Database $database,
        object $data,
        string $adminPath
    ): ?string {
        if (!self::IsValidSlug($slug) || !self::Exists($slug) || !self::IsEnabled($slug))
            return null;

        if (!SessionManager::IsLogged() || !SessionManager::HasPermission(Permissions::ADMIN_PANEL_ACCESS))
            return null;

        $adminPath = trim($adminPath, '/');

        if ($adminPath === '')
            $adminPath = 'admin';

        try
        {
            $path = self::NormalizeAdminRoutePath($path);
        }
        catch (RuntimeException $e)
        {
            return null;
        }

        if (!isset(self::$adminRoutes[$slug][$path]))
            return null;

        $route = self::$adminRoutes[$slug][$path];
        $options = $route['options'];
        $method = Request::Method();

        if ($options['methods'] !== [])
        {
            $allowed = $options['methods'];
            $check = $method === 'HEAD' && in_array('GET', $allowed, true) ? 'GET' : $method;

            if (!in_array($check, $allowed, true))
                self::DenyRoute($options, 405, 'Method not allowed');
        }

        if ($options['permission'] > 0 && !SessionManager::HasPermission($options['permission']))
            self::DenyRoute($options, 403, 'Forbidden');

        if ($options['csrf']
            && !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)
            && !SessionManager::ValidateCsrfToken(Request::CsrfToken()))
        {
            self::DenyRoute($options, 403, 'Invalid request token');
        }

        $result = ($route['handler'])([
            'slug' => $slug,
            'database' => $database,
            'data' => $data,
            'segments' => $path === '' ? [] : explode('/', $path),
            'path' => $path,
            'method' => $method,
            'admin_url' => UrlManager::GetPath() . rawurlencode($adminPath) . '/' . self::ADMIN_NAMESPACE . '/' . rawurlencode($slug) . '/',
            'url' => self::AdminRouteUrl($slug, $path, $adminPath),
        ]);

        if (is_array($result))
            Response::Json($result);

        if ($result instanceof Template)
            return $result->template;

        if (is_string($result))
            return $result;

        return '';
    }

    /**
     * Register a migration. Callbacks run once per version, in ascending order.
     */
    public static function AddMigration(string $slug, int $version, callable $callback): void
    {
        if (!self::IsValidSlug($slug))
            throw new RuntimeException('Invalid mod slug for migration: ' . $slug);

        if ($version < 1)
            throw new RuntimeException('Mod migration versions must be positive integers.');

        foreach (self::$migrations[$slug] ?? [] as $migration)
        {
            if ($migration['version'] === $version)
                throw new RuntimeException('Duplicate mod migration version: ' . $version);
        }

        self::$migrations[$slug][] = [
            'version' => $version,
            'callback' => $callback,
        ];
    }

    /**
     * Register a variable that themes can use as {mod:<slug>.<name>}.
     *
     * String values are treated as trusted HTML. Callables are resolved when a
     * template containing the placeholder loads and receive a small context
     * array with the template and theme names.
     *
     * @param string|callable $value
     */
    public static function AddThemeVariable(string $slug, string $name, string|callable $value): void
    {
        if (!self::IsValidSlug($slug))
            throw new RuntimeException('Invalid mod slug for theme variable: ' . $slug);

        if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1)
            throw new RuntimeException('Invalid mod theme variable name: ' . $name);

        $key = $slug . '.' . $name;

        if (isset(self::$themeVariables[$key]))
            throw new RuntimeException('Theme variable already registered: {mod:' . $key . '}');

        self::$themeVariables[$key] = [
            'slug' => $slug,
            'value' => $value,
            'callable' => !is_string($value) && is_callable($value),
        ];
    }

    public static function HasThemeVariable(string $key): bool
    {
        return isset(self::$themeVariables[$key]);
    }

    /**
     * Resolve a registered theme variable, or return null when it is unknown.
     *
     * @param array<string, mixed> $context
     */
    public static function ResolveThemeVariable(string $key, array $context = []): ?string
    {
        if (!isset(self::$themeVariables[$key]))
            return null;

        if (isset(self::$resolvingVariables[$key]))
            return '';

        $variable = self::$themeVariables[$key];
        self::$resolvingVariables[$key] = true;

        try
        {
            $value = $variable['callable']
                ? ($variable['value'])($context)
                : $variable['value'];
        }
        catch (Throwable $e)
        {
            Log::Exception($e, 'BitBoard mod theme variable failed: ' . $key);

            return '';
        }
        finally
        {
            unset(self::$resolvingVariables[$key]);
        }

        if ($value === null)
            return '';

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Render a template from app/mods/<slug>/templates/.
     *
     * Template names use forward slashes and omit the .html extension, for
     * example "chat/widget". Variables are escaped and inserted as {key}
     * placeholders. The normal template pass still resolves {t:...},
     * {mod:...}, and shared URL placeholders.
     *
     * @param array<string, scalar|null> $variables
     */
    public static function RenderTemplate(string $slug, string $template, array $variables = []): string
    {
        if (!self::IsValidSlug($slug))
            throw new RuntimeException('Invalid mod slug for template: ' . $slug);

        $template = trim(str_replace('\\', '/', $template), '/');

        if ($template === '' || strlen($template) > 128 || str_contains($template, "\0"))
            throw new RuntimeException('Invalid mod template path.');

        if (preg_match('#^[a-z0-9][a-z0-9_/-]*$#', $template) !== 1)
            throw new RuntimeException('Invalid mod template path: ' . $template);

        foreach (explode('/', $template) as $segment)
        {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_starts_with($segment, '.'))
                throw new RuntimeException('Invalid mod template path: ' . $template);
        }

        $root = realpath(self::ModDirectory($slug) . '/templates');

        if ($root === false)
            throw new RuntimeException('Mod template directory not found.');

        $path = realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $template) . '.html');

        if ($path === false || !is_file($path))
            throw new RuntimeException('Mod template not found: ' . $template);

        $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        if (!str_starts_with($path, $prefix))
            throw new RuntimeException('Invalid mod template path: ' . $template);

        $renderer = new Template($root . DIRECTORY_SEPARATOR, $template, true);

        foreach ($variables as $key => $value)
        {
            if (!is_string($key) || preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/', $key) !== 1)
                throw new RuntimeException('Invalid mod template variable name.');

            if (!is_scalar($value) && $value !== null)
                throw new RuntimeException('Invalid mod template value for: ' . $key);

            $renderer->AddEscapedEntry('{' . $key . '}', (string) $value);
        }

        $renderer->Replace();

        return $renderer->template;
    }

    /**
     * Build a public URL for a file inside the mod's assets directory.
     */
    public static function AssetUrl(string $slug, string $relative = ''): string
    {
        if (!self::IsValidSlug($slug))
            throw new RuntimeException('Invalid mod slug for asset: ' . $slug);

        $relative = trim(str_replace('\\', '/', $relative), '/');
        $base = UrlManager::GetPath() . 'mod/' . rawurlencode($slug) . '/assets/';

        if ($relative === '')
            return $base;

        if (!self::IsSafeAssetPath($relative))
            throw new RuntimeException('Invalid mod asset path: ' . $relative);

        $segments = array_map(
            static fn (string $segment): string => rawurlencode($segment),
            explode('/', $relative)
        );

        return $base . implode('/', $segments);
    }

    /**
     * Dispatch a /mod/<slug>/... request. Returns false when no route matches.
     */
    public static function DispatchPage(Database $database, object $data): bool
    {
        $segments = isset($data->actionParameters) && is_array($data->actionParameters)
            ? $data->actionParameters
            : [];

        if (($segments[0] ?? '') !== 'mod')
            return false;

        $slug = $segments[1] ?? null;

        if (!is_string($slug) || !self::IsValidSlug($slug) || !self::Exists($slug) || !self::IsEnabled($slug))
            return false;

        $remaining = array_slice($segments, 2);

        if (($remaining[0] ?? '') === 'assets')
        {
            self::ServeAsset($slug, array_slice($remaining, 1));
            return true;
        }

        $path = implode('/', $remaining);

        if (!isset(self::$routes[$slug][$path]))
            return false;

        $route = self::$routes[$slug][$path];
        $options = $route['options'];
        $method = Request::Method();

        if ($options['methods'] !== [])
        {
            $allowed = $options['methods'];
            $check = $method === 'HEAD' && in_array('GET', $allowed, true) ? 'GET' : $method;

            if (!in_array($check, $allowed, true))
                self::DenyRoute($options, 405, 'Method not allowed');
        }

        if ($options['auth'] && !SessionManager::IsLogged())
            self::DenyRoute($options, 401, 'Unauthorized');

        if ($options['permission'] > 0)
        {
            if (!SessionManager::IsLogged())
                self::DenyRoute($options, 401, 'Unauthorized');

            if (!SessionManager::HasPermission($options['permission']))
                self::DenyRoute($options, 403, 'Forbidden');
        }

        if ($options['csrf']
            && !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)
            && !SessionManager::ValidateCsrfToken(Request::CsrfToken()))
        {
            self::DenyRoute($options, 403, 'Invalid request token');
        }

        $result = ($route['handler'])([
            'slug' => $slug,
            'database' => $database,
            'data' => $data,
            'segments' => $remaining,
            'path' => $path,
            'method' => $method,
        ]);

        if (is_array($result))
            Response::Json($result);

        if (is_string($result))
            Response::Text($result);

        return true;
    }

    /**
     * Whether a request path is a mod route registered with the "login"
     * option. Such routes belong to a sign-in flow (for example an OAuth
     * callback) and stay reachable when the forum requires login.
     *
     * @param array<int, string> $segments Request path segments.
     */
    public static function IsLoginRoute(array $segments): bool
    {
        if (($segments[0] ?? '') !== 'mod' || !isset($segments[1]) || !is_string($segments[1]))
            return false;

        $slug = $segments[1];

        if (!self::IsValidSlug($slug) || !self::IsEnabled($slug))
            return false;

        $path = implode('/', array_slice($segments, 2));

        return !empty(self::$routes[$slug][$path]['options']['login']);
    }

    /**
     * Stop a route request that failed auth, permission, method, or CSRF checks.
     *
     * @param array{auth: bool, permission: int, methods: array<int, string>, json: bool, csrf: bool} $options
     */
    private static function DenyRoute(array $options, int $status, string $message): void
    {
        if ($options['json'])
            Response::Json(['error' => $message], $status);

        if ($status === 401)
            UrlManager::Redirect(UrlManager::GetPath() . 'login');

        if ($status === 403)
            throw new ForbiddenException();

        Response::Text($message, $status);
    }

    /**
     * Validate and normalize an admin route path.
     */
    private static function NormalizeAdminRoutePath(string $path): string
    {
        $path = trim(str_replace('\\', '/', $path), '/');

        if (strlen($path) > 128)
            throw new RuntimeException('Mod admin route is too long.');

        if ($path !== '' && preg_match('#^[a-z0-9][a-z0-9_/-]*$#', $path) !== 1)
            throw new RuntimeException('Invalid mod admin route: ' . $path);

        if ($path !== '')
        {
            foreach (explode('/', $path) as $segment)
            {
                if ($segment === '' || $segment === '.' || $segment === '..')
                    throw new RuntimeException('Invalid mod admin route: ' . $path);
            }
        }

        return $path;
    }

    /**
     * @param array{auth?: bool, permission?: int, methods?: array<int, string>, json?: bool, csrf?: bool} $options
     * @return array{auth: bool, permission: int, methods: array<int, string>, json: bool, csrf: bool}
     */
    private static function NormalizeRouteOptions(array $options): array
    {
        $normalized = [
            'auth' => false,
            'permission' => 0,
            'methods' => [],
            'json' => false,
            'csrf' => false,
            'login' => false,
        ];

        foreach ($options as $key => $value)
        {
            if ($key === 'auth' || $key === 'json' || $key === 'csrf' || $key === 'login')
            {
                if (!is_bool($value))
                    throw new RuntimeException('Mod route option "' . $key . '" must be a boolean.');

                $normalized[$key] = $value;
                continue;
            }

            if ($key === 'permission')
            {
                if (!is_int($value) || $value < 0)
                    throw new RuntimeException('Mod route permission must be a non-negative integer.');

                $normalized['permission'] = $value;
                continue;
            }

            if ($key === 'methods')
            {
                if (!is_array($value))
                    throw new RuntimeException('Mod route methods must be an array.');

                $methods = [];

                foreach ($value as $method)
                {
                    if (!is_string($method) || !in_array(strtoupper($method), self::ROUTE_METHODS, true))
                        throw new RuntimeException('Invalid mod route method.');

                    $methods[] = strtoupper($method);
                }

                $normalized['methods'] = array_values(array_unique($methods));
                continue;
            }

            throw new RuntimeException('Unknown mod route option: ' . (string) $key);
        }

        return $normalized;
    }

    /**
     * @return array{enabled: string[], errors: array<string, string>, schema: array<string, int>}
     */
    private static function ReadState(): array
    {
        $state = ['enabled' => [], 'errors' => [], 'schema' => []];
        $file = self::StateFile();

        if (!is_file($file))
            return $state;

        $raw = @file_get_contents($file);

        if ($raw === false)
            return $state;

        $data = json_decode($raw, true);

        if (!is_array($data))
            return $state;

        foreach (($data['enabled'] ?? []) as $slug)
        {
            if (is_string($slug) && self::IsValidSlug($slug))
                $state['enabled'][] = $slug;
        }

        $state['enabled'] = array_values(array_unique($state['enabled']));

        foreach (($data['errors'] ?? []) as $slug => $message)
        {
            if (is_string($slug) && is_string($message) && self::IsValidSlug($slug))
                $state['errors'][$slug] = $message;
        }

        foreach (($data['schema'] ?? []) as $slug => $version)
        {
            if (is_string($slug) && self::IsValidSlug($slug) && is_int($version) && $version > 0)
                $state['schema'][$slug] = $version;
        }

        return $state;
    }

    /**
     * @param array{enabled: string[], errors: array<string, string>, schema: array<string, int>} $state
     */
    private static function WriteState(array $state): bool
    {
        $file = self::StateFile();
        $directory = dirname($file);

        if (!is_dir($directory) && !@mkdir($directory, 0775, true))
            return false;

        $encoded = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($encoded === false)
            return false;

        $temporary = $file . '.tmp';

        if (@file_put_contents($temporary, $encoded . "\n", LOCK_EX) === false)
            return false;

        return @rename($temporary, $file);
    }

    /**
     * Run a callback while holding the mod state file lock.
     *
     * @param callable(): mixed $callback
     */
    private static function WithStateLock(callable $callback): mixed
    {
        $file = self::StateFile();
        $directory = dirname($file);

        if (!is_dir($directory) && !@mkdir($directory, 0775, true))
            return false;

        $handle = @fopen($file . '.lock', 'c');

        if ($handle === false)
            return false;

        try
        {
            if (!flock($handle, LOCK_EX))
                return false;

            return $callback();
        }
        finally
        {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /**
     * Read, mutate, and write the state while holding the state lock.
     *
     * @param callable(array): void $mutator
     */
    private static function MutateState(callable $mutator): bool
    {
        $result = self::WithStateLock(static function () use ($mutator): bool {
            $state = self::ReadState();
            $mutator($state);

            return self::WriteState($state);
        });

        return $result === true;
    }

    public static function RecordError(string $slug, string $message): void
    {
        self::MutateState(static function (array &$state) use ($slug, $message): void {
            $state['errors'][$slug] = function_exists('mb_substr')
                ? mb_substr($message, 0, 500)
                : substr($message, 0, 500);
        });
    }

    public static function ClearError(string $slug): void
    {
        self::WithStateLock(static function () use ($slug): void {
            $state = self::ReadState();

            if (!isset($state['errors'][$slug]))
                return;

            unset($state['errors'][$slug]);
            self::WriteState($state);
        });
    }

    public static function SchemaVersion(string $slug): int
    {
        return (int) (self::ReadState()['schema'][$slug] ?? 0);
    }

    /**
     * Remove a mod's settings and state entries after its directory is deleted.
     */
    public static function DeleteData(string $slug): void
    {
        if (!self::IsValidSlug($slug))
            return;

        $file = self::SettingsFile($slug);

        if (is_file($file))
            @unlink($file);

        self::MutateState(static function (array &$state) use ($slug): void {
            unset($state['errors'][$slug], $state['schema'][$slug]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public static function Settings(string $slug): array
    {
        if (!self::IsValidSlug($slug))
            return [];

        $file = self::SettingsFile($slug);

        if (!is_file($file))
            return [];

        $raw = @file_get_contents($file);

        if ($raw === false || strlen($raw) > 262144)
            return [];

        $data = json_decode($raw, true);

        if (!is_array($data))
            return [];

        $settings = [];

        foreach ($data as $key => $value)
        {
            if (is_string($key) && self::IsValidSettingKey($key) && self::IsJsonValue($value))
                $settings[$key] = $value;
        }

        return $settings;
    }

    public static function Setting(string $slug, string $key, mixed $default = null): mixed
    {
        if (!self::IsValidSettingKey($key))
            return $default;

        $settings = self::Settings($slug);

        return array_key_exists($key, $settings) ? $settings[$key] : $default;
    }

    public static function SetSetting(string $slug, string $key, mixed $value): void
    {
        if (!self::IsValidSettingKey($key))
            throw new RuntimeException('Invalid mod setting key: ' . $key);

        $settings = self::Settings($slug);
        $settings[$key] = $value;
        self::SaveSettings($slug, $settings);
    }

    /**
     * @param array<string, mixed> $settings
     */
    public static function SaveSettings(string $slug, array $settings): void
    {
        if (!self::IsValidSlug($slug))
            throw new RuntimeException('Invalid mod slug for settings: ' . $slug);

        $clean = [];

        foreach ($settings as $key => $value)
        {
            if (!is_string($key) || !self::IsValidSettingKey($key))
                throw new RuntimeException('Invalid mod setting key: ' . $key);

            if (!self::IsJsonValue($value))
                throw new RuntimeException('Invalid mod setting value for: ' . $key);

            $clean[$key] = $value;
        }

        $file = self::SettingsFile($slug);
        $directory = dirname($file);

        if (!is_dir($directory) && !@mkdir($directory, 0775, true))
            throw new RuntimeException('Unable to create the mod settings directory.');

        $encoded = json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($encoded === false)
            throw new RuntimeException('Unable to encode mod settings.');

        if (strlen($encoded) > 262144)
            throw new RuntimeException('Mod settings are too large.');

        $temporary = $file . '.tmp';

        if (@file_put_contents($temporary, $encoded . "\n", LOCK_EX) === false)
            throw new RuntimeException('Unable to write mod settings.');

        if (!@rename($temporary, $file))
            throw new RuntimeException('Unable to save mod settings.');
    }

    private static function ClearRegistrations(string $slug): void
    {
        foreach (self::$listeners as $event => $listeners)
        {
            self::$listeners[$event] = array_values(array_filter(
                $listeners,
                static fn (array $listener): bool => $listener['slug'] !== $slug
            ));

            if (self::$listeners[$event] === [])
                unset(self::$listeners[$event]);
        }

        foreach (self::$filters as $filter => $listeners)
        {
            self::$filters[$filter] = array_values(array_filter(
                $listeners,
                static fn (array $listener): bool => $listener['slug'] !== $slug
            ));

            if (self::$filters[$filter] === [])
                unset(self::$filters[$filter]);
        }

        foreach (self::$themeVariables as $key => $variable)
        {
            if ($variable['slug'] === $slug)
                unset(self::$themeVariables[$key]);
        }

        unset(self::$routes[$slug], self::$adminRoutes[$slug], self::$adminNav[$slug], self::$migrations[$slug]);
    }

    private static function ApplyMigrations(string $slug, Database $database): void
    {
        $pending = self::$migrations[$slug] ?? [];

        if ($pending === [])
            return;

        usort($pending, static fn (array $a, array $b): int => $a['version'] <=> $b['version']);

        $current = self::SchemaVersion($slug);

        foreach ($pending as $migration)
        {
            if ($migration['version'] <= $current)
                continue;

            ($migration['callback'])($database);

            $current = (int) $migration['version'];

            if (!self::RecordSchemaVersion($slug, $current))
                throw new RuntimeException('Unable to record the mod schema version.');
        }
    }

    private static function RecordSchemaVersion(string $slug, int $version): bool
    {
        return self::MutateState(static function (array &$state) use ($slug, $version): void {
            $state['schema'][$slug] = $version;
        });
    }

    private static function ServeAsset(string $slug, array $segments): void
    {
        $path = self::AssetPath($slug, implode('/', $segments));

        if ($path === null)
            Response::Text('Not found', 404);

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $size = (int) filesize($path);
        $modified = (int) filemtime($path);
        $etag = '"' . dechex($modified) . '-' . dechex($size) . '"';

        if (Request::Header('If-None-Match') === $etag)
        {
            http_response_code(304);
            header('ETag: ' . $etag);
            exit;
        }

        header('Content-Type: ' . (self::ASSET_TYPES[$extension] ?? 'application/octet-stream'));
        header('Content-Length: ' . $size);
        header('Cache-Control: public, max-age=86400');
        header('ETag: ' . $etag);
        header('X-Content-Type-Options: nosniff');

        readfile($path);
        exit;
    }

    private static function AssetPath(string $slug, string $relative): ?string
    {
        $relative = trim(str_replace('\\', '/', $relative), '/');

        if (!self::IsSafeAssetPath($relative))
            return null;

        $root = realpath(self::ModDirectory($slug) . '/assets');

        if ($root === false)
            return null;

        $path = realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative));

        if ($path === false || !is_file($path))
            return null;

        $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return str_starts_with($path, $prefix) ? $path : null;
    }

    private static function IsSafeAssetPath(string $relative): bool
    {
        if ($relative === '' || strlen($relative) > 255 || str_contains($relative, "\0") || str_contains($relative, '\\'))
            return false;

        foreach (explode('/', $relative) as $segment)
        {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_starts_with($segment, '.'))
                return false;

            if (preg_match('/^[A-Za-z0-9._ -]+$/', $segment) !== 1)
                return false;
        }

        return in_array(strtolower(pathinfo($relative, PATHINFO_EXTENSION)), self::ASSET_EXTENSIONS, true);
    }

    private static function IsValidSettingKey(string $key): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key) === 1;
    }

    private static function IsJsonValue(mixed $value, int $depth = 0): bool
    {
        if ($depth > 8)
            return false;

        if ($value === null || is_scalar($value))
            return true;

        if (!is_array($value))
            return false;

        foreach ($value as $key => $item)
        {
            if (!is_string($key) && !is_int($key))
                return false;

            if (!self::IsJsonValue($item, $depth + 1))
                return false;
        }

        return true;
    }

    private static function HasBom(string $path): bool
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false)
            return false;

        $prefix = fread($handle, 3);
        fclose($handle);

        return $prefix === "\xEF\xBB\xBF";
    }

    /**
     * @return array{0: array, 1: string}
     */
    private static function ReadManifest(string $slug): array
    {
        if (!self::IsValidSlug($slug))
            return self::$manifestCache[$slug] = [self::MANIFEST_FIELDS, 'Invalid mod slug.'];

        if (isset(self::$manifestCache[$slug]))
            return self::$manifestCache[$slug];

        $metadata = self::MANIFEST_FIELDS;
        $file = self::ModDirectory($slug) . '/mod.json';

        if (!is_file($file))
            return self::$manifestCache[$slug] = [$metadata, 'Missing mod.json.'];

        $raw = @file_get_contents($file);

        if ($raw === false)
            return self::$manifestCache[$slug] = [$metadata, 'Unable to read mod.json.'];

        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        $data = json_decode($raw, true);

        if (!is_array($data))
            return self::$manifestCache[$slug] = [$metadata, 'Invalid mod.json.'];

        foreach (['name', 'slug', 'desc', 'version', 'author', 'contact'] as $field)
        {
            if (isset($data[$field]) && is_string($data[$field]))
                $metadata[$field] = trim($data[$field]);
        }

        if ($metadata['desc'] === '' && isset($data['description']) && is_string($data['description']))
            $metadata['desc'] = trim($data['description']);

        if (isset($data['api']) && is_int($data['api']))
            $metadata['api'] = $data['api'];

        if (isset($data['requires']) && is_array($data['requires']))
        {
            foreach (['php', 'core'] as $requirement)
            {
                if (isset($data['requires'][$requirement]) && is_string($data['requires'][$requirement]))
                    $metadata['requires'][$requirement] = trim($data['requires'][$requirement]);
            }
        }

        $settingGroups = [];

        if (isset($data['setting_groups']))
        {
            [$settingGroups, $groupsError] = self::ParseSettingGroups($data['setting_groups']);

            if ($groupsError !== '')
                return self::$manifestCache[$slug] = [$metadata, $groupsError];

            $metadata['setting_groups'] = $settingGroups;
        }

        if (isset($data['settings']))
        {
            [$settings, $settingsError] = self::ParseSettingsSchema($data['settings'], $settingGroups);

            if ($settingsError !== '')
                return self::$manifestCache[$slug] = [$metadata, $settingsError];

            $metadata['settings'] = $settings;
        }

        return self::$manifestCache[$slug] = [$metadata, ''];
    }

    /**
     * @return array{0: array<int, array{id: string, label: string, description: string, icon: string}>, 1: string}
     */
    private static function ParseSettingGroups(mixed $raw): array
    {
        if (!is_array($raw))
            return [[], 'Manifest setting_groups must be an array.'];

        $groups = [];
        $seen = [];

        foreach ($raw as $group)
        {
            if (!is_array($group))
                return [[], 'Invalid setting group definition.'];

            $id = isset($group['id']) && is_string($group['id']) ? trim($group['id']) : '';
            $label = isset($group['label']) && is_string($group['label']) ? trim($group['label']) : '';
            $description = isset($group['description']) && is_string($group['description']) ? trim($group['description']) : '';
            $icon = isset($group['icon']) && is_string($group['icon']) ? trim($group['icon']) : '';

            if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $id) !== 1)
                return [[], 'Invalid setting group id.'];

            if (isset($seen[$id]))
                return [[], 'Duplicate setting group id: ' . $id];

            if ($label === '' || self::Length($label) > 80)
                return [[], 'Setting group labels must be between 1 and 80 characters.'];

            if (self::Length($description) > 200)
                return [[], 'Setting group descriptions must be 200 characters or fewer.'];

            if ($icon !== '' && preg_match('/^ti-[a-z0-9-]+$/', $icon) !== 1)
                return [[], 'Invalid setting group icon for: ' . $id];

            $groups[] = [
                'id' => $id,
                'label' => $label,
                'description' => $description,
                'icon' => $icon,
            ];

            $seen[$id] = true;
        }

        return [$groups, ''];
    }

    /**
     * @param array<int, array{id: string, label: string, description: string, icon: string}> $groups
     * @return array{0: array, 1: string}
     */
    private static function ParseSettingsSchema(mixed $raw, array $groups = []): array
    {
        if (!is_array($raw))
            return [[], 'Manifest settings must be an array.'];

        $schema = [];
        $seen = [];
        $groupIDs = [];

        foreach ($groups as $group)
            $groupIDs[(string) $group['id']] = true;

        foreach ($raw as $field)
        {
            if (!is_array($field))
                return [[], 'Invalid mod setting definition.'];

            $key = isset($field['key']) && is_string($field['key']) ? trim($field['key']) : '';
            $label = isset($field['label']) && is_string($field['label']) ? trim($field['label']) : '';
            $type = isset($field['type']) && is_string($field['type']) ? strtolower(trim($field['type'])) : 'text';
            $hint = isset($field['hint']) && is_string($field['hint']) ? trim($field['hint']) : '';

            if (!self::IsValidSettingKey($key))
                return [[], 'Invalid mod setting key.'];

            if (isset($seen[$key]))
                return [[], 'Duplicate mod setting key: ' . $key];

            if ($label === '' || self::Length($label) > 80)
                return [[], 'Mod setting labels must be between 1 and 80 characters.'];

            if (self::Length($hint) > 200)
                return [[], 'Mod setting hints must be 200 characters or fewer.'];

            $group = '';

            if (isset($field['group']))
            {
                if (!is_string($field['group']))
                    return [[], 'Setting group must be a string.'];

                $group = trim($field['group']);

                if ($group !== '' && !isset($groupIDs[$group]))
                    return [[], 'Unknown setting group: ' . $group];
            }

            if (!in_array($type, self::SETTINGS_TYPES, true))
                return [[], 'Unsupported mod setting type: ' . $type];

            $options = [];

            if ($type === 'select')
            {
                if (!isset($field['options']) || !is_array($field['options']) || $field['options'] === [])
                    return [[], 'Select settings must define options.'];

                foreach ($field['options'] as $optionValue => $optionLabel)
                {
                    if ((!is_string($optionValue) && !is_int($optionValue)) || !is_string($optionLabel))
                        return [[], 'Invalid select option for: ' . $key];

                    $options[(string) $optionValue] = $optionLabel;
                }
            }

            $hasDefault = array_key_exists('default', $field);
            $default = $hasDefault ? $field['default'] : null;

            if ($type === 'select' && !$hasDefault)
                $default = array_key_first($options);

            $normalized = null;
            $defaultError = '';

            if (!self::NormalizeSettingDefault($type, $default, $options, $normalized, $defaultError))
                return [[], $defaultError];

            $schema[] = [
                'key' => $key,
                'label' => $label,
                'type' => $type,
                'default' => $normalized,
                'hint' => $hint,
                'options' => $options,
                'group' => $group,
            ];

            $seen[$key] = true;
        }

        return [$schema, ''];
    }

    /**
     * @param array<string, string> $options
     */
    private static function NormalizeSettingDefault(
        string $type,
        mixed $value,
        array $options,
        mixed &$normalized,
        string &$error
    ): bool {
        $error = '';
        $normalized = null;

        if ($type === 'checkbox')
        {
            if ($value === null)
            {
                $normalized = false;
                return true;
            }

            if (!is_bool($value) && $value !== 0 && $value !== 1)
            {
                $error = 'Checkbox setting defaults must be booleans.';
                return false;
            }

            $normalized = (bool) $value;
            return true;
        }

        if ($type === 'number')
        {
            if ($value === null || $value === '')
            {
                $normalized = 0;
                return true;
            }

            if (!is_numeric($value))
            {
                $error = 'Number setting defaults must be numeric.';
                return false;
            }

            $normalized = str_contains((string) $value, '.') ? (float) $value : (int) $value;
            return true;
        }

        if ($type === 'select')
        {
            if (!is_string($value) || !array_key_exists($value, $options))
            {
                $error = 'Select setting defaults must be one of the declared options.';
                return false;
            }

            $normalized = $value;
            return true;
        }

        if ($value === null)
            $value = '';

        if (!is_string($value))
        {
            $error = 'Text setting defaults must be strings.';
            return false;
        }

        $normalized = $value;
        return true;
    }

    private static function Length(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
    }

    /**
     * @param array<int, array{slug: string, priority: int, sequence: int, callback: callable}> $listeners
     * @return array<int, array{slug: string, priority: int, sequence: int, callback: callable}>
     */
    private static function Sorted(array $listeners): array
    {
        usort($listeners, static function (array $a, array $b): int {
            return $a['priority'] <=> $b['priority'] ?: $a['sequence'] <=> $b['sequence'];
        });

        return $listeners;
    }
}

?>
