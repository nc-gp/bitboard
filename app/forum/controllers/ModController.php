<?php

declare(strict_types=1);

namespace App\Forum\Controllers;

use FilesystemIterator;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

use App\Classes\Mods\ModManager;
use App\Classes\SessionManager;
use App\Classes\Slug;
use App\Classes\Translator;

/**
 * Admin-side mod installation, creation, and deletion.
 */
class ModController
{
    private const MAX_UPLOAD_BYTES = 10 * 1024 * 1024;
    private const MAX_EXTRACTED_BYTES = 30 * 1024 * 1024;
    private const MAX_FILES = 2000;

    private const ALLOWED_EXTENSIONS = [
        'php', 'json', 'md', 'txt', 'html', 'css', 'js', 'webp', 'png', 'jpg', 'jpeg',
        'gif', 'svg', 'ico', 'woff', 'woff2', 'ttf', 'otf', 'map',
    ];

    /**
     * @return array{ok: bool, message: string}
     */
    public static function Enable(string $slug): array
    {
        return ModManager::SetEnabled($slug, true);
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public static function Disable(string $slug): array
    {
        return ModManager::SetEnabled($slug, false);
    }

    /**
     * @return array{ok: bool, message: string, slug?: string, name?: string}
     */
    public static function Upgrade(string $slug, array $file): array
    {
        if (!ModManager::Exists($slug))
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.not_found')];

        if (ModManager::IsEnabled($slug))
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.disable_before_upgrade')];

        return self::Install($file, true, $slug);
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public static function Delete(string $slug): array
    {
        if (!ModManager::Exists($slug))
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.not_found')];

        if (ModManager::IsEnabled($slug))
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.disable_before_delete')];

        $root = realpath(ModManager::Directory());
        $target = realpath(ModManager::ModDirectory($slug));

        if ($root === false || $target === false || dirname($target) !== $root)
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.invalid_path')];

        try
        {
            self::RemoveDirectory($target);
            ModManager::DeleteData($slug);
        }
        catch (Throwable $e)
        {
            error_log('BitBoard mod delete failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.delete_failed')];
        }

        return ['ok' => true, 'message' => Translator::Get('admin.mods.messages.deleted')];
    }

    /**
     * Read declared settings merged with their defaults.
     *
     * @return array<string, mixed>
     */
    public static function Settings(string $slug): array
    {
        $inspection = ModManager::Inspect($slug);

        if (!$inspection['valid'])
            return [];

        $saved = ModManager::Settings($slug);
        $values = [];

        foreach ($inspection['settings'] as $field)
        {
            $key = (string) $field['key'];
            $values[$key] = array_key_exists($key, $saved) ? $saved[$key] : $field['default'];
        }

        return $values;
    }

    /**
     * Validate and save settings declared in the mod manifest.
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, message: string}
     */
    public static function SaveSettings(string $slug, array $input): array
    {
        $inspection = ModManager::Inspect($slug);

        if (!$inspection['valid'])
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.settings_invalid', ['error' => $inspection['error']])];

        if ($inspection['settings'] === [])
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.no_settings')];

        $current = ModManager::Settings($slug);
        $values = [];

        foreach ($inspection['settings'] as $field)
        {
            $key = (string) $field['key'];
            $type = (string) $field['type'];
            $label = (string) $field['label'];

            if ($type === 'checkbox')
            {
                $value = $input[$key] ?? null;
                $values[$key] = is_scalar($value)
                    && !in_array((string) $value, ['', '0'], true);
                continue;
            }

            $raw = isset($input[$key]) && is_scalar($input[$key]) ? (string) $input[$key] : '';

            if ($type === 'password')
            {
                $values[$key] = $raw === ''
                    ? ($current[$key] ?? $field['default'])
                    : $raw;
                continue;
            }

            if ($type === 'number')
            {
                if ($raw === '')
                {
                    $values[$key] = $field['default'];
                    continue;
                }

                if (!is_numeric($raw))
                    return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.invalid_number', ['label' => $label])];

                $values[$key] = str_contains($raw, '.') ? (float) $raw : (int) $raw;
                continue;
            }

            if ($type === 'select')
            {
                $values[$key] = isset($field['options'][$raw]) ? $raw : $field['default'];
                continue;
            }

            if ($type === 'textarea')
            {
                $values[$key] = $raw;
                continue;
            }

            $raw = trim($raw);

            if ($type === 'url' && $raw !== '' && filter_var($raw, FILTER_VALIDATE_URL) === false)
                return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.invalid_url', ['label' => $label])];

            if ($type === 'email' && $raw !== '' && filter_var($raw, FILTER_VALIDATE_EMAIL) === false)
                return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.invalid_email', ['label' => $label])];

            $values[$key] = $raw;
        }

        try
        {
            ModManager::SaveSettings($slug, $values);
        }
        catch (Throwable $e)
        {
            error_log('BitBoard mod settings save failed: ' . $e->getMessage());

            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.settings_failed')];
        }

        ModManager::Dispatch('mod.settings.updated', [
            'slug' => $slug,
            'user_id' => SessionManager::UserId(),
            'settings' => $values,
        ]);

        return ['ok' => true, 'message' => Translator::Get('admin.mods.messages.settings_saved')];
    }

    /**
     * @return array{ok: bool, message: string, slug?: string, name?: string}
     */
    public static function Create(string $name, string $slug, string $description = '', string $author = ''): array
    {
        $name = trim($name);
        $description = trim($description);
        $author = trim($author);

        if ($name === '' || mb_strlen($name) > 64)
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.name_length')];

        if (mb_strlen($description) > 256)
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.description_length')];

        $slug = self::SlugFromName($slug !== '' ? $slug : $name);

        if (!ModManager::IsValidSlug($slug))
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.folder_invalid')];

        if (ModManager::Exists($slug))
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.exists')];

        if (!self::IsWritableDirectory(ModManager::Directory()))
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.directory_not_writable')];

        $destination = ModManager::ModDirectory($slug);

        try
        {
            if (!mkdir($destination, 0777, true))
                throw new \RuntimeException('Unable to create the mod directory.');

            $manifest = [
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'version' => '1.0.0',
                'author' => $author,
                'contact' => '',
                'api' => ModManager::API_VERSION,
                'requires' => [
                    'core' => ModManager::CORE_VERSION,
                    'php' => '8.0',
                ],
            ];

            self::WriteFile($destination . '/mod.json', json_encode(
                $manifest,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            ) . "\n");

            self::WriteFile($destination . '/Mod.php', self::SkeletonEntry());
            self::WriteFile($destination . '/README.md', '# ' . $name . "\n\n" . ($description !== '' ? $description : 'A BitBoard mod.') . "\n");
        }
        catch (Throwable $e)
        {
            self::RemoveDirectory($destination);
            error_log('BitBoard mod create failed: ' . $e->getMessage());

            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.create_failed')];
        }

        $inspection = ModManager::Inspect($slug);

        if (!$inspection['valid'])
        {
            self::RemoveDirectory($destination);
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.created_incomplete', ['error' => $inspection['error']])];
        }

        return ['ok' => true, 'message' => Translator::Get('admin.mods.messages.created', ['name' => $name]), 'slug' => $slug, 'name' => $name];
    }

    /**
     * @return array{ok: bool, message: string, slug?: string, name?: string}
     */
    public static function Install(array $file, bool $replace = false, ?string $expectedSlug = null): array
    {
        if (!class_exists(PharData::class))
            return ['ok' => false, 'message' => Translator::Get('admin.packages.zip_unavailable')];

        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

        if ($error === UPLOAD_ERR_NO_FILE)
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.choose_zip')];

        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE)
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.zip_server_limit')];

        if ($error !== UPLOAD_ERR_OK)
            return ['ok' => false, 'message' => Translator::Get('admin.packages.upload_failed')];

        if ((int) ($file['size'] ?? 0) > self::MAX_UPLOAD_BYTES)
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.zip_too_large')];

        if (!is_uploaded_file((string) ($file['tmp_name'] ?? '')))
            return ['ok' => false, 'message' => Translator::Get('admin.packages.upload_invalid')];

        if (strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION)) !== 'zip')
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.zip_only')];

        $temporary = tempnam(sys_get_temp_dir(), 'bb-mod-');

        if ($temporary === false)
            return ['ok' => false, 'message' => Translator::Get('admin.packages.upload_prepare_failed')];

        $archivePath = $temporary . '.zip';

        if (!move_uploaded_file((string) $file['tmp_name'], $archivePath))
        {
            @unlink($temporary);
            return ['ok' => false, 'message' => Translator::Get('admin.packages.upload_store_failed')];
        }

        @unlink($temporary);
        $result = self::InstallFromArchive($archivePath, $replace, $expectedSlug);
        @unlink($archivePath);

        return $result;
    }

    /**
     * Install from a local ZIP path. Exposed for verification.
     *
     * @return array{ok: bool, message: string, slug?: string, name?: string}
     */
    public static function InstallFromArchive(string $archivePath, bool $replace = false, ?string $expectedSlug = null): array
    {
        if (!self::IsWritableDirectory(ModManager::Directory()))
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.directory_not_writable')];

        try
        {
            $archive = new PharData($archivePath);
        }
        catch (Throwable $e)
        {
            return ['ok' => false, 'message' => Translator::Get('admin.packages.archive_open_failed')];
        }

        $prefix = 'phar://' . str_replace('\\', '/', (string) realpath($archivePath)) . '/';
        $files = [];
        $total = 0;

        try
        {
            $iterator = new RecursiveIteratorIterator($archive, RecursiveIteratorIterator::LEAVES_ONLY);

            foreach ($iterator as $file)
            {
                $path = str_replace('\\', '/', $file->getPathname());

                if (!str_starts_with($path, $prefix))
                    continue;

                $name = substr($path, strlen($prefix));

                if ($name === '' || str_ends_with($name, '/'))
                    continue;

                if (!self::IsSafeRelativePath($name))
                    return ['ok' => false, 'message' => Translator::Get('admin.packages.archive_unsafe')];

                $total += (int) $file->getSize();

                if ($total > self::MAX_EXTRACTED_BYTES || count($files) >= self::MAX_FILES)
                    return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.archive_too_large')];

                $files[$name] = $file->getPathname();
            }
        }
        catch (Throwable $e)
        {
            return ['ok' => false, 'message' => Translator::Get('admin.packages.archive_read_failed')];
        }

        $manifest = null;
        $top = '';

        if (isset($files['mod.json']))
            $manifest = 'mod.json';
        else
        {
            $candidates = [];

            foreach (array_keys($files) as $name)
            {
                if (preg_match('#^([^/]+)/mod\.json$#', $name, $match) === 1)
                    $candidates[] = $match[1];
            }

            if (count($candidates) === 1)
            {
                $top = $candidates[0];
                $manifest = $top . '/mod.json';
            }
        }

        if ($manifest === null)
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.manifest_missing')];

        $slug = $top !== '' ? strtolower($top) : '';

        if ($slug === '')
        {
            $raw = (string) @file_get_contents($prefix . $manifest);
            $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
            $metadata = json_decode($raw, true);
            $manifestSlug = is_array($metadata) && isset($metadata['slug']) && is_string($metadata['slug'])
                ? strtolower(trim($metadata['slug']))
                : '';

            $slug = $manifestSlug !== ''
                ? $manifestSlug
                : self::SlugFromName(is_array($metadata) && isset($metadata['name']) && is_string($metadata['name'])
                    ? $metadata['name']
                    : pathinfo($archivePath, PATHINFO_FILENAME));
        }

        if (!ModManager::IsValidSlug($slug))
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.folder_name_invalid')];

        if ($expectedSlug !== null && $expectedSlug !== $slug)
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.unexpected_mod')];

        $exists = ModManager::Exists($slug);

        if ($exists && !$replace)
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.exists')];

        if ($exists && ModManager::IsEnabled($slug))
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.disable_before_upgrade')];

        $replace = $replace && $exists;
        $destination = ModManager::ModDirectory($slug);
        $staging = $replace
            ? ModManager::Directory() . '/.upgrade-' . $slug . '-' . self::RandomSuffix()
            : $destination;

        if (!mkdir($staging, 0777, true))
            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.directory_failed')];

        foreach ($files as $name => $source)
        {
            if ($top !== '' && !str_starts_with($name, $top . '/'))
                continue;

            $relative = $top !== '' ? substr($name, strlen($top) + 1) : $name;

            if ($relative === '' || !self::IsSafeRelativePath($relative))
            {
                self::RemoveDirectory($staging);
                return ['ok' => false, 'message' => Translator::Get('admin.packages.archive_unsafe')];
            }

            $target = $staging . '/' . $relative;

            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0777, true))
            {
                self::RemoveDirectory($staging);
                return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.files_create_failed')];
            }

            $contents = @file_get_contents($source);

            if ($contents === false)
            {
                self::RemoveDirectory($staging);
                return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.files_write_failed')];
            }

            if (in_array(strtolower(pathinfo($relative, PATHINFO_EXTENSION)), ['php', 'json', 'html', 'css', 'js', 'md', 'txt', 'svg'], true))
                $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;

            if (@file_put_contents($target, $contents) === false)
            {
                self::RemoveDirectory($staging);
                return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.files_write_failed')];
            }
        }

        $backup = '';

        if ($replace)
        {
            $backup = ModManager::Directory() . '/.backup-' . $slug . '-' . self::RandomSuffix();

            if (!@rename($destination, $backup))
            {
                self::RemoveDirectory($staging);
                return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.upgrade_prepare_failed')];
            }

            if (!@rename($staging, $destination))
            {
                if (!@rename($backup, $destination))
                    error_log('BitBoard mod upgrade restore failed: ' . $slug);

                self::RemoveDirectory($staging);
                return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.replace_failed')];
            }
        }

        ModManager::ForgetManifest($slug);
        $inspection = ModManager::Inspect($slug);

        if (!$inspection['valid'])
        {
            if ($replace)
            {
                self::RemoveDirectory($destination);

                if (!@rename($backup, $destination))
                    error_log('BitBoard mod upgrade rollback failed: ' . $slug);

                ModManager::ForgetManifest($slug);
            }
            else
            {
                self::RemoveDirectory($destination);
            }

            return ['ok' => false, 'message' => Translator::Get('admin.mods.messages.installed_incomplete', ['error' => $inspection['error']])];
        }

        if ($replace)
        {
            self::RemoveDirectory($backup);
            ModManager::ClearError($slug);
        }

        return [
            'ok' => true,
            'message' => Translator::Get($replace ? 'admin.mods.messages.upgraded' : 'admin.mods.messages.installed', ['name' => $inspection['name']]),
            'slug' => $slug,
            'name' => $inspection['name'],
        ];
    }

    private static function IsSafeRelativePath(string $path): bool
    {
        if ($path === '' || strlen($path) > 255 || str_contains($path, "\0") || str_contains($path, '\\') || str_starts_with($path, '/'))
            return false;

        foreach (explode('/', $path) as $segment)
        {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_starts_with($segment, '.'))
                return false;

            if (preg_match('/^[A-Za-z0-9._ -]+$/', $segment) !== 1)
                return false;

            if (preg_match('/\.(?:phtml|phar|cgi|pl|py|sh|asp|aspx|jsp|ini|htaccess|user\.ini)$/i', $segment) === 1)
                return false;
        }

        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::ALLOWED_EXTENSIONS, true);
    }

    private static function WriteFile(string $path, string $contents): void
    {
        if (@file_put_contents($path, $contents) === false)
            throw new \RuntimeException('Unable to write ' . basename($path) . '.');
    }

    private static function SkeletonEntry(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

use App\Classes\Database;
use App\Classes\Mods\ModContext;

return static function (ModContext $mod): void {
    // Register hooks here. For example:
    // $mod->on('post.created', static function (array $event): void {
    //     // React to a new reply.
    // });

    // Expose a value to themes as {mod:<slug>.<name>}. String values are
    // trusted HTML; callables are resolved when a template is rendered.
    // $mod->variable('widget', static function (array $context): string {
    //     return $mod->render('widget');
    // });

    // Public routes live under /mod/<slug>/. Return an array for JSON.
    // Route options can require auth, a permission, specific methods, and CSRF.
    // $mod->route('ping', static function (array $context): array {
    //     return ['ok' => true];
    // }, ['auth' => true, 'json' => true]);

    // Filters transform rendered values. Register them once during boot.
    // $mod->filter('post.display', static function (mixed $value, array $context): string {
    //     return (string) $value;
    // });

    // Admin pages live under /<admin>/ext/<slug>/.
    // $mod->adminPage('', static function (array $context): string {
    //     return '<p>Hello from the admin page.</p>';
    // });
    // $mod->adminNav('Example', '', 'ti-puzzle');

    // Run versioned schema migrations once per version.
    // $mod->migration(1, static function (Database $db): void {
    //     $db->Query('CREATE TABLE IF NOT EXISTS bit_mod_example_items (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY)');
    // });
};

?>
PHP;
    }

    private static function RemoveDirectory(string $directory): void
    {
        if (!is_dir($directory))
            return;

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item)
        {
            if ($item->isDir())
                @rmdir($item->getPathname());
            else
                @unlink($item->getPathname());
        }

        @rmdir($directory);
    }

    private static function IsWritableDirectory(string $directory): bool
    {
        if (!is_dir($directory))
            @mkdir($directory, 0775, true);

        return is_dir($directory) && is_writable($directory);
    }

    private static function SlugFromName(string $name): string
    {
        $slug = Slug::FromTitle($name, 64);

        return $slug === 'thread' ? 'mod' : $slug;
    }

    private static function RandomSuffix(): string
    {
        try
        {
            return bin2hex(random_bytes(4));
        }
        catch (Throwable $e)
        {
            return (string) mt_rand(100000, 999999);
        }
    }
}

?>
