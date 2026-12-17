<?php

declare(strict_types=1);

namespace App\Classes\Install;

use App\Classes\Database;
use RuntimeException;

/**
 * Writes app/config.php from validated installer or test configuration.
 */
final class ConfigWriter
{
    /**
     * @param array<string, mixed> $config
     *
     * @throws RuntimeException When the configuration is incomplete or the file
     *                          cannot be written.
     */
    public static function Write(string $file, array $config): void
    {
        $driver = Database::ConfiguredDriver($config);
        $lines = ['<?php', ''];

        if ($driver === 'sqlite')
        {
            $path = Database::SqlitePath($config);
            $relative = self::RelativeSqlitePath($path);

            $lines[] = '$config["driver"] = ' . var_export('sqlite', true) . ';';
            $lines[] = '$config["path"] = ' . var_export($relative, true) . ';';
        }
        elseif ($driver === 'mysql')
        {
            foreach (['host', 'user', 'pass', 'name'] as $key)
            {
                if (!isset($config[$key]) || !is_string($config[$key]))
                    throw new RuntimeException('Missing MySQL configuration value: ' . $key);

                $lines[] = '$config["' . $key . '"] = ' . var_export($config[$key], true) . ';';
            }
        }
        else
        {
            throw new RuntimeException('Unsupported database driver: ' . $driver);
        }

        $lines[] = '';
        $lines[] = '?>';

        $data = implode("\n", $lines) . "\n";

        if (@file_put_contents($file, $data, LOCK_EX) === false)
            throw new RuntimeException('Unable to write configuration file: ' . $file);
    }

    /**
     * Store SQLite config paths relative to the project root when possible so
     * deployments remain movable.
     */
    private static function RelativeSqlitePath(string $absolutePath): string
    {
        $root = dirname(__DIR__, 3);
        $normalizedRoot = rtrim(str_replace('\\', '/', (string) realpath($root)), '/');
        $normalizedPath = str_replace('\\', '/', $absolutePath);

        if (DIRECTORY_SEPARATOR === '\\')
        {
            if (strncasecmp($normalizedPath, $normalizedRoot . '/', strlen($normalizedRoot) + 1) === 0)
                return substr($normalizedPath, strlen($normalizedRoot) + 1);
        }
        elseif (str_starts_with($normalizedPath, $normalizedRoot . '/'))
        {
            return substr($normalizedPath, strlen($normalizedRoot) + 1);
        }

        return $normalizedPath;
    }
}
