<?php

declare(strict_types=1);

namespace App\Classes\Mods;

use App\Classes\Database;
use App\Classes\Request;
use App\Classes\SessionManager;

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

    public function filter(string $filter, callable $callback, int $priority = 10): void
    {
        ModManager::AddFilter($this->slug, $filter, $callback, $priority);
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
     */
    public function route(string $path, callable $handler): void
    {
        ModManager::AddRoute($this->slug, $path, $handler);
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

    /**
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
