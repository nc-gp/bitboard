<?php

declare(strict_types=1);

namespace App\Classes\Mods;

use App\Classes\AdminPath;
use App\Classes\Database;
use App\Classes\LoginProviders;
use App\Classes\ForbiddenException;
use App\Classes\Request;
use App\Classes\Response;
use App\Classes\SessionManager;
use App\Classes\UrlManager;

/**
 * API surface handed to an enabled mod during boot.
 */
final class ModContext
{
    /**
     * @param array{slug: string, name: string, desc: string, version: string, author: string, contact: string, api: int, requires: array, settings: array, enabled: bool, valid: bool, error: string, last_error: string} $metadata
     */
    public function __construct(
        private Database $database,
        private string $slug,
        private array $metadata
    ) {
    }

    public function on(string $event, callable $callback, int $priority = 10): void
    {
        ModManager::Listen($this->slug, $event, $callback, $priority);
    }

    /**
     * Register a filter. Callbacks receive the current value and a context
     * array, and return the replacement value.
     */
    public function filter(string $filter, callable $callback, int $priority = 10): void
    {
        ModManager::AddFilter($this->slug, $filter, $callback, $priority);
    }

    /**
     * Apply every filter registered for a name.
     *
     * @param array<string, mixed> $context
     */
    public function applyFilter(string $filter, mixed $value, array $context = []): mixed
    {
        return ModManager::ApplyFilter($filter, $value, $context);
    }

    /**
     * Expose a value to themes as {mod:<slug>.<name>}.
     *
     * String values are trusted HTML and are inserted after {t:...} resolution.
     * Use Translator::Get() or render() when a value needs translated text. A
     * callable is evaluated when a template that contains the placeholder is
     * loaded; it receives a context array with "template" and "theme" keys.
     *
     * @param string|callable $value
     */
    public function variable(string $name, string|callable $value): void
    {
        ModManager::AddThemeVariable($this->slug, $name, $value);
    }

    /**
     * Register a public route at /mod/<slug>/<path>.
     *
     * Supported options: auth, permission, methods, json, and csrf. See
     * docs/MODS.md for the full route option reference.
     *
     * @param array{auth?: bool, permission?: int, methods?: array<int, string>, json?: bool, csrf?: bool, login?: bool} $options
     */
    public function route(string $path, callable $handler, array $options = []): void
    {
        ModManager::AddRoute($this->slug, $path, $handler, $options);
    }

    /**
     * Build a public URL for a mod route.
     */
    public function url(string $path = ''): string
    {
        return ModManager::RouteUrl($this->slug, $path);
    }

    /**
     * Register an admin page under /<admin>/ext/<slug>/<path>.
     *
     * @param array{auth?: bool, permission?: int, methods?: array<int, string>, json?: bool, csrf?: bool} $options
     */
    public function adminPage(string $path, callable $handler, array $options = []): void
    {
        ModManager::AddAdminRoute($this->slug, $path, $handler, $options);
    }

    /**
     * Register an admin sidebar item.
     *
     * @param array{permission?: int, position?: int} $options
     */
    public function adminNav(string $label, string $path = '', string $icon = 'ti-puzzle', array $options = []): void
    {
        ModManager::AddAdminNav($this->slug, $label, $path, $icon, $options);
    }

    /**
     * Build an admin URL for a mod page.
     */
    public function adminUrl(string $path = ''): string
    {
        return ModManager::AdminRouteUrl($this->slug, $path, AdminPath::FromDatabase($this->database));
    }

    /**
     * Build a public URL for a file inside the mod's assets directory.
     */
    public function asset(string $relative = ''): string
    {
        return ModManager::AssetUrl($this->slug, $relative);
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return ModManager::Setting($this->slug, $key, $default);
    }

    /**
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        return ModManager::Settings($this->slug);
    }

    public function setSetting(string $key, mixed $value): void
    {
        ModManager::SetSetting($this->slug, $key, $value);
    }

    /**
     * @param array<string, mixed> $settings
     */
    public function saveSettings(array $settings): void
    {
        ModManager::SaveSettings($this->slug, $settings);
    }

    /**
     * Register a migration. Callbacks run once per version, in ascending order.
     */
    public function migration(int $version, callable $callback): void
    {
        ModManager::AddMigration($this->slug, $version, $callback);
    }

    public function schemaVersion(): int
    {
        return ModManager::SchemaVersion($this->slug);
    }

    public function loggedIn(): bool
    {
        return SessionManager::IsLogged();
    }

    public function userId(): int
    {
        return SessionManager::UserId();
    }

    public function csrf(): string
    {
        return SessionManager::CsrfToken();
    }

    public function csrfValid(): bool
    {
        return SessionManager::ValidateCsrfToken(Request::CsrfToken());
    }

    public function requireLogin(): void
    {
        if (!SessionManager::IsLogged())
            UrlManager::Redirect(UrlManager::GetPath() . 'login');
    }

    public function hasPermission(int $permission): bool
    {
        return SessionManager::HasPermission($permission);
    }

    /**
     * Require a signed-in member with the given permission flag.
     *
     * @throws ForbiddenException when the member lacks the permission.
     */
    public function requirePermission(int $permission): void
    {
        $this->requireLogin();

        if (!SessionManager::HasPermission($permission))
            throw new ForbiddenException();
    }

    /**
     * Account ID linked to an external identity of this provider, or 0.
     */
    public function providerUser(string $provider, string $providerUserId): int
    {
        return LoginProviders::FindUser($this->database, $provider, $providerUserId);
    }

    /**
     * @return array<string, array{provider_user_id: string, display_name: string, created_at: string}>
     */
    public function providerLinks(int $userId): array
    {
        return LoginProviders::LinksForUser($this->database, $userId);
    }

    /**
     * Link an external identity to an account. Throws LoginProviderException
     * with a translated message when the identity belongs to someone else.
     */
    public function linkProvider(string $provider, string $providerUserId, int $userId, string $displayName = ''): void
    {
        LoginProviders::Link($this->database, $provider, $providerUserId, $userId, $displayName);
    }

    public function unlinkProvider(string $provider, int $userId): bool
    {
        return LoginProviders::Unlink($this->database, $provider, $userId);
    }

    /**
     * Sign a linked member in. Throws LoginProviderException on refusal.
     */
    public function loginWithProvider(int $userId, string $provider): void
    {
        LoginProviders::LoginUser($this->database, $userId, $provider);
    }

    /**
     * Create and link an account for a provider identity with a verified
     * email address. Throws LoginProviderException on refusal.
     */
    public function registerWithProvider(
        object $forumData,
        string $provider,
        string $providerUserId,
        string $username,
        string $email,
        string $displayName = '',
        string $avatarUrl = ''
    ): int {
        return LoginProviders::RegisterUser($this->database, $forumData, $provider, $providerUserId, $username, $email, $displayName, $avatarUrl);
    }

    /**
     * Queue a one-time notice for a core page: "login", "register", or
     * "account" (settings).
     */
    public function notice(string $page, string $message, bool $success = false): void
    {
        if (!in_array($page, ['login', 'register', 'account'], true))
            return;

        SessionManager::AddInformation($page, $message, true, $success ? '53, 255, 53' : null);
    }

    public function method(): string
    {
        return Request::Method();
    }

    public function isPost(): bool
    {
        return Request::IsPost();
    }

    public function redirect(string $url): void
    {
        UrlManager::Redirect($url);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function json(array $data, int $status = 200): void
    {
        Response::Json($data, $status);
    }

    public function text(string $text, int $status = 200): void
    {
        Response::Text($text, $status);
    }

    /**
     * Render a template from the mod's templates directory.
     *
     * Template names are lowercase paths without the .html extension, for
     * example "chat/widget". Variables are escaped by default.
     *
     * @param array<string, scalar|null> $variables
     */
    public function render(string $template, array $variables = []): string
    {
        return ModManager::RenderTemplate($this->slug, $template, $variables);
    }

    public function database(): Database
    {
        return $this->database;
    }

    public function slug(): string
    {
        return $this->slug;
    }

    /**
     * @return array{slug: string, name: string, desc: string, version: string, author: string, contact: string, api: int, requires: array, settings: array, enabled: bool, valid: bool, error: string, last_error: string}
     */
    public function metadata(): array
    {
        return $this->metadata;
    }

    public function path(string $relative = ''): string
    {
        $relative = str_replace('\\', '/', ltrim($relative, '/'));

        if ($relative === '')
            return ModManager::ModDirectory($this->slug);

        foreach (explode('/', $relative) as $segment)
        {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_starts_with($segment, '.'))
                throw new \RuntimeException('Invalid mod path.');
        }

        return ModManager::ModDirectory($this->slug) . '/' . $relative;
    }
}

?>
