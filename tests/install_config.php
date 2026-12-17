<?php

declare(strict_types=1);

use App\Classes\Database;
use App\Classes\DatabaseException;
use App\Classes\Install\ConfigWriter;

require_once dirname(__DIR__) . '/auto_loader.php';

$failed = 0;
$tempFiles = [];

function check(bool $condition, string $message): void
{
    global $failed;

    if ($condition)
    {
        echo 'ok - ' . $message . PHP_EOL;
        return;
    }

    $failed++;
    fwrite(STDERR, 'FAIL - ' . $message . PHP_EOL);
}

function expectThrow(callable $callback, string $class, string $message): void
{
    try
    {
        $callback();
        check(false, $message);
    }
    catch (Throwable $e)
    {
        check(
            $e instanceof $class,
            $message . ($e instanceof $class ? '' : ' (got ' . get_class($e) . ': ' . $e->getMessage() . ')')
        );
    }
}

function readConfigFile(string $file): array
{
    $config = [];
    require $file;

    return $config;
}

$suffix = bin2hex(random_bytes(4));
$tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'opencode';

if (!is_dir($tempDir))
    mkdir($tempDir, 0777, true);

$newTempFile = static function (string $label) use ($tempDir, $suffix, &$tempFiles): string {
    $path = $tempDir . DIRECTORY_SEPARATOR . 'bb_config_' . $label . '_' . $suffix . '.php';
    $tempFiles[] = $path;

    return $path;
};

register_shutdown_function(static function () use (&$tempFiles): void {
    foreach ($tempFiles as $file)
    {
        if (is_file($file))
            @unlink($file);
    }
});

try
{
    check(Database::ConfiguredDriver([]) === 'mysql', 'ConfiguredDriver defaults to mysql when absent');
    check(Database::ConfiguredDriver(['driver' => '']) === 'mysql', 'ConfiguredDriver defaults to mysql when empty');
    check(Database::ConfiguredDriver(['driver' => ' SQLite ']) === 'sqlite', 'ConfiguredDriver trims and normalizes the driver name');

    $relativeSqlitePath = 'app/storage/bb_config_test_' . $suffix . '.sqlite';
    $sqliteConfigFile = $newTempFile('sqlite');

    ConfigWriter::Write($sqliteConfigFile, ['driver' => 'sqlite', 'path' => $relativeSqlitePath]);

    check(is_file($sqliteConfigFile), 'ConfigWriter creates a sqlite config file');
    $sqliteConfig = readConfigFile($sqliteConfigFile);
    check(($sqliteConfig['driver'] ?? null) === 'sqlite', 'sqlite config selects the sqlite driver');
    check(($sqliteConfig['path'] ?? null) === $relativeSqlitePath, 'sqlite config stores the relative path');
    check(!isset($sqliteConfig['host'], $sqliteConfig['user'], $sqliteConfig['pass'], $sqliteConfig['name']), 'sqlite config omits mysql keys');

    $resolvedSqlitePath = Database::SqlitePath($sqliteConfig);
    $expectedSqliteDirectory = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'storage');
    check($resolvedSqlitePath === $expectedSqliteDirectory . DIRECTORY_SEPARATOR . basename($relativeSqlitePath), 'sqlite config path resolves under app/storage');

    $absoluteSqlitePath = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativeSqlitePath);
    $absoluteConfigFile = $newTempFile('sqlite_absolute');
    ConfigWriter::Write($absoluteConfigFile, ['driver' => 'sqlite', 'path' => $absoluteSqlitePath]);
    $absoluteConfig = readConfigFile($absoluteConfigFile);
    check(($absoluteConfig['path'] ?? null) === $relativeSqlitePath, 'ConfigWriter stores absolute sqlite paths project-relative');

    $mysqlConfigFile = $newTempFile('mysql');
    $mysqlValues = [
        'host' => '127.0.0.1',
        'user' => 'forum_user',
        'pass' => "p'a\\ss\"word",
        'name' => 'bitboard_test',
    ];
    ConfigWriter::Write($mysqlConfigFile, $mysqlValues);
    $mysqlConfig = readConfigFile($mysqlConfigFile);
    check($mysqlConfig === $mysqlValues, 'ConfigWriter preserves mysql values through var_export');
    check(!array_key_exists('driver', $mysqlConfig), 'mysql config omits the driver key for legacy compatibility');
    check(Database::ConfiguredDriver($mysqlConfig) === 'mysql', 'mysql config defaults to the mysql driver');

    $invalidFile = $newTempFile('invalid');
    expectThrow(
        static fn () => ConfigWriter::Write($invalidFile, ['driver' => 'pgsql']),
        RuntimeException::class,
        'unsupported driver is rejected by ConfigWriter'
    );
    check(!is_file($invalidFile), 'unsupported driver does not create a config file');

    expectThrow(
        static fn () => ConfigWriter::Write($invalidFile, ['driver' => 'mysql', 'host' => 'localhost', 'user' => 'u', 'pass' => 'p']),
        RuntimeException::class,
        'incomplete mysql config is rejected by ConfigWriter'
    );
    expectThrow(
        static fn () => ConfigWriter::Write($invalidFile, ['driver' => 'sqlite']),
        DatabaseException::class,
        'missing sqlite path is rejected by ConfigWriter'
    );
    expectThrow(
        static fn () => ConfigWriter::Write($invalidFile, ['driver' => 'sqlite', 'path' => 'app/Classes/outside.sqlite']),
        DatabaseException::class,
        'sqlite path outside app/storage is rejected'
    );
    expectThrow(
        static fn () => ConfigWriter::Write($invalidFile, ['driver' => 'sqlite', 'path' => '../outside.sqlite']),
        DatabaseException::class,
        'sqlite traversal path is rejected'
    );
    expectThrow(
        static fn () => ConfigWriter::Write($invalidFile, ['driver' => 'sqlite', 'path' => 'app/storage/missing_dir/test.sqlite']),
        DatabaseException::class,
        'sqlite path with a missing parent directory is rejected'
    );
    check(!is_file($invalidFile), 'rejected configs never create a config file');
}
finally
{
    foreach ($tempFiles as $file)
    {
        if (is_file($file))
            @unlink($file);
    }
}

if ($failed > 0)
{
    fwrite(STDERR, $failed . ' test(s) failed.' . PHP_EOL);
    exit(1);
}

echo PHP_EOL . 'All installer config tests passed.' . PHP_EOL;
exit(0);
