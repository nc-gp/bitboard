#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/auto_loader.php';

use App\Classes\Database;
use App\Classes\DatabaseException;
use App\Classes\Log;
use App\Classes\Mods\ModManager;
use App\Classes\Schema;

const BB_ROOT = __DIR__ . '/..';

$command = $argv[1] ?? 'help';

switch ($command)
{
    case 'backup':
        exit(Backup(LoadConfig(), $argv[2] ?? null));
    case 'restore':
        if (!isset($argv[2]))
            Fail('Usage: php tools/bitboard.php restore <file> [--force]');
        exit(Restore(LoadConfig(), $argv[2], in_array('--force', $argv, true)));
    case 'health':
        exit(Health(LoadConfig()));
    case 'mods':
        exit(Mods());
    case 'help':
    case '--help':
    case '-h':
        Usage();
        exit(0);
    default:
        Fail('Unknown command: ' . $command . PHP_EOL . 'Run: php tools/bitboard.php help');
}

function Usage(): void
{
    echo 'BitBoard operations' . PHP_EOL . PHP_EOL;
    echo '  php tools/bitboard.php backup [path]' . PHP_EOL;
    echo '  php tools/bitboard.php restore <file> [--force]' . PHP_EOL;
    echo '  php tools/bitboard.php health' . PHP_EOL;
    echo '  php tools/bitboard.php mods' . PHP_EOL . PHP_EOL;
    echo 'Backups default to app/storage/backups/bitboard-YYYYmmdd-HHMMSS.sql for MySQL' . PHP_EOL;
    echo 'and bitboard-YYYYmmdd-HHMMSS.sqlite for SQLite.' . PHP_EOL;
}

function LoadConfig(): array
{
    $config = [];
    $path = BB_ROOT . '/app/config.php';

    if (!is_file($path))
        Fail('Missing app/config.php. Run the installer first.');

    require $path;

    try
    {
        $driver = Database::ConfiguredDriver($config);
    }
    catch (DatabaseException $e)
    {
        Fail($e->getMessage());
    }

    if ($driver === 'sqlite')
    {
        $config['driver'] = 'sqlite';

        try
        {
            Database::SqlitePath($config);
        }
        catch (DatabaseException $e)
        {
            Fail($e->getMessage());
        }

        return $config;
    }

    if ($driver !== 'mysql')
        Fail('Unsupported database driver: ' . $driver);

    if (!isset($config['host'], $config['user'], $config['pass'], $config['name']))
        Fail('app/config.php does not define host, user, pass, and name.');

    $config['driver'] = 'mysql';

    return $config;
}

function ConfigDriver(array $config): string
{
    return Database::ConfiguredDriver($config);
}

function Connect(array $config): mysqli
{
    try
    {
        return OpenConnection($config);
    }
    catch (Throwable $e)
    {
        Fail($e->getMessage());
    }
}

function OpenConnection(array $config): mysqli
{
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = @new mysqli($config['host'], $config['user'], $config['pass']);

    if ($db->connect_errno)
        throw new RuntimeException('Database connection failed: ' . $db->connect_error);

    if (!$db->select_db($config['name']))
        throw new RuntimeException('Unable to select database "' . $config['name'] . '": ' . $db->error);

    $db->set_charset('utf8mb4');

    return $db;
}

function OpenSqlitePdo(string $file): PDO
{
    $pdo = new PDO('sqlite:' . str_replace('\\', '/', $file), null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA busy_timeout = 5000');

    return $pdo;
}

function Backup(array $config, ?string $path): int
{
    if (ConfigDriver($config) === 'sqlite')
        return BackupSqlite($config, $path);

    return BackupMySql($config, $path);
}

function Restore(array $config, string $file, bool $force): int
{
    if (ConfigDriver($config) === 'sqlite')
        return RestoreSqlite($config, $file, $force);

    return RestoreMySql($config, $file, $force);
}

function BackupMySql(array $config, ?string $path): int
{
    $db = Connect($config);
    $path = $path !== null && trim($path) !== ''
        ? $path
        : BB_ROOT . '/app/storage/backups/bitboard-' . date('Ymd-His') . '.sql';

    $directory = dirname($path);

    if (!is_dir($directory) && !@mkdir($directory, 0775, true))
        Fail('Unable to create backup directory: ' . $directory);

    $output = @fopen($path, 'wb');

    if ($output === false)
        Fail('Unable to write backup file: ' . $path);

    fwrite($output, "-- BitBoard database backup\n");
    fwrite($output, '-- Generated: ' . date('c') . "\n");
    fwrite($output, '-- Database: ' . $config['name'] . "\n\n");
    fwrite($output, "SET NAMES utf8mb4;\n");
    fwrite($output, "SET FOREIGN_KEY_CHECKS=0;\n\n");

    $tablesResult = $db->query('SHOW TABLES');

    if ($tablesResult === false)
        Fail('Unable to list tables: ' . $db->error);

    $tables = [];

    while ($row = $tablesResult->fetch_row())
        $tables[] = (string) $row[0];

    $tablesResult->free();

    foreach ($tables as $table)
    {
        $quoted = QuoteIdentifier($table);
        $create = $db->query('SHOW CREATE TABLE ' . $quoted);

        if ($create === false)
            Fail('Unable to read schema for ' . $table . ': ' . $db->error);

        $createRow = $create->fetch_row();
        $create->free();

        if ($createRow === null)
            Fail('Empty schema result for ' . $table);

        fwrite($output, '-- Table: ' . $table . "\n");
        fwrite($output, 'DROP TABLE IF EXISTS ' . $quoted . ";\n");
        fwrite($output, $createRow[1] . ";\n\n");

        $rows = $db->query('SELECT * FROM ' . $quoted, MYSQLI_USE_RESULT);

        if ($rows === false)
            Fail('Unable to read rows from ' . $table . ': ' . $db->error);

        $fields = $rows->fetch_fields();
        $columns = array_map(static fn(object $field): string => QuoteIdentifier($field->name), $fields);
        $columnList = implode(', ', $columns);
        $buffer = [];

        while ($row = $rows->fetch_row())
        {
            $values = array_map(static fn(mixed $value): string => SqlValue($db, $value), $row);
            $buffer[] = '(' . implode(', ', $values) . ')';

            if (count($buffer) >= 50)
            {
                fwrite($output, 'INSERT INTO ' . $quoted . ' (' . $columnList . ') VALUES ' . implode(', ', $buffer) . ";\n");
                $buffer = [];
            }
        }

        if (count($buffer) > 0)
            fwrite($output, 'INSERT INTO ' . $quoted . ' (' . $columnList . ') VALUES ' . implode(', ', $buffer) . ";\n");

        fwrite($output, "\n");
        $rows->free();
    }

    fwrite($output, "SET FOREIGN_KEY_CHECKS=1;\n");
    fclose($output);
    @chmod($path, 0600);
    $db->close();

    $size = (int) filesize($path);
    Log::Info('Database backup created', ['path' => $path, 'bytes' => $size]);

    echo 'Backup written: ' . $path . PHP_EOL;
    echo 'Size: ' . number_format($size) . ' bytes' . PHP_EOL;

    return 0;
}

function RestoreMySql(array $config, string $file, bool $force): int
{
    if (!is_file($file) || !is_readable($file))
        Fail('Backup file is not readable: ' . $file);

    $db = Connect($config);
    $tables = $db->query('SHOW TABLES');

    if ($tables === false)
        Fail('Unable to inspect the database: ' . $db->error);

    $tableCount = $tables->num_rows;
    $tables->free();

    if ($tableCount > 0 && !$force)
        Fail('Refusing to restore into a non-empty database. Re-run with --force after taking a backup.');

    $sql = file_get_contents($file);

    if ($sql === false)
        Fail('Unable to read backup file: ' . $file);

    if (!$db->multi_query($sql))
        Fail('Restore failed: ' . $db->error);

    do
    {
        if ($result = $db->store_result())
            $result->free();

        if ($db->errno)
            Fail('Restore failed: ' . $db->error);
    }
    while ($db->more_results() && $db->next_result());

    $db->close();

    Log::Info('Database restored', ['file' => $file]);

    echo 'Restore completed from: ' . $file . PHP_EOL;

    return 0;
}

function BackupSqlite(array $config, ?string $path): int
{
    try
    {
        $source = Database::SqlitePath($config);
    }
    catch (Throwable $e)
    {
        Fail($e->getMessage());
    }

    if (!is_file($source))
        Fail('SQLite database file does not exist: ' . $source);

    $path = $path !== null && trim($path) !== ''
        ? $path
        : BB_ROOT . '/app/storage/backups/bitboard-' . date('Ymd-His') . '.sqlite';

    if (is_dir($path))
        Fail('Backup path is a directory: ' . $path);

    if (SameFilePath($path, $source))
        Fail('Backup path must be different from the configured SQLite database file.');

    $directory = dirname($path);

    if (!is_dir($directory) && !@mkdir($directory, 0775, true))
        Fail('Unable to create backup directory: ' . $directory);

    $temp = $path . '.tmp-' . bin2hex(random_bytes(4));

    try
    {
        $pdo = OpenSqlitePdo($source);
        $pdo->exec('VACUUM INTO ' . $pdo->quote($temp));
        $pdo = null;
    }
    catch (Throwable $e)
    {
        if (is_file($temp))
            @unlink($temp);

        Fail('SQLite backup failed: ' . $e->getMessage());
    }

    if (!is_file($temp) || filesize($temp) === 0)
    {
        if (is_file($temp))
            @unlink($temp);

        Fail('SQLite backup failed: snapshot file was not created.');
    }

    if (is_file($path) && !@unlink($path))
    {
        @unlink($temp);
        Fail('Unable to replace existing backup file: ' . $path);
    }

    if (!@rename($temp, $path))
    {
        @unlink($temp);
        Fail('Unable to write backup file: ' . $path);
    }

    @chmod($path, 0600);
    $size = (int) filesize($path);
    Log::Info('Database backup created', ['path' => $path, 'bytes' => $size, 'driver' => 'sqlite']);

    echo 'Backup written: ' . $path . PHP_EOL;
    echo 'Size: ' . number_format($size) . ' bytes' . PHP_EOL;

    return 0;
}

function RestoreSqlite(array $config, string $file, bool $force): int
{
    if (!is_file($file) || !is_readable($file))
        Fail('Backup file is not readable: ' . $file);

    $header = @file_get_contents($file, false, null, 0, 16);

    if ($header !== "SQLite format 3\0")
        Fail('Backup file is not a valid SQLite database: ' . $file);

    try
    {
        $check = OpenSqlitePdo($file);
        $integrity = $check->query('PRAGMA integrity_check')->fetchColumn();
        $check = null;
    }
    catch (Throwable $e)
    {
        Fail('Backup file is not a valid SQLite database: ' . $e->getMessage());
    }

    if ($integrity !== 'ok')
        Fail('Backup file failed SQLite integrity check: ' . (string) $integrity);

    try
    {
        $target = Database::SqlitePath($config);
    }
    catch (Throwable $e)
    {
        Fail($e->getMessage());
    }

    $nonEmpty = false;

    if (is_file($target) && filesize($target) > 0)
    {
        try
        {
            $existing = OpenSqlitePdo($target);
            $count = (int) $existing->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchColumn();
            $existing = null;
            $nonEmpty = $count > 0;
        }
        catch (Throwable $e)
        {
            $nonEmpty = true;
        }
    }

    if ($nonEmpty && !$force)
        Fail('Refusing to restore into a non-empty database. Re-run with --force after taking a backup.');

    $directory = dirname($target);

    if (!is_dir($directory) || !is_writable($directory))
        Fail('SQLite database directory is not writable: ' . $directory);

    $temp = $target . '.restore-' . bin2hex(random_bytes(4));

    if (!@copy($file, $temp))
        Fail('Unable to stage SQLite restore in: ' . $directory);

    if (is_file($target) && !@unlink($target))
    {
        @unlink($temp);
        Fail('Unable to replace existing SQLite database file: ' . $target);
    }

    foreach ([$target . '-wal', $target . '-shm', $target . '-journal'] as $sidecar)
    {
        if (is_file($sidecar))
            @unlink($sidecar);
    }

    if (!@rename($temp, $target))
    {
        @unlink($temp);
        Fail('Unable to restore SQLite database file: ' . $target);
    }

    @chmod($target, 0600);
    Log::Info('Database restored', ['file' => $file, 'driver' => 'sqlite']);

    echo 'Restore completed from: ' . $file . PHP_EOL;

    return 0;
}

function Mods(): int
{
    $mods = ModManager::ListMods();

    if ($mods === [])
    {
        echo 'No mods installed.' . PHP_EOL;
        return 0;
    }

    $failures = 0;
    $warnings = 0;

    foreach ($mods as $mod)
    {
        $status = !$mod['valid'] ? 'INVALID' : ($mod['enabled'] ? 'ENABLED' : 'disabled');
        $meta = array_filter([$mod['version'], $mod['author']]);

        echo '[' . $status . '] ' . $mod['name'] . ' (' . $mod['slug'] . ')'
            . ($meta !== [] ? ' - ' . implode(' / ', $meta) : '') . PHP_EOL;

        if ($mod['error'] !== '')
            echo '  error: ' . $mod['error'] . PHP_EOL;

        if ($mod['last_error'] !== '')
            echo '  boot error: ' . $mod['last_error'] . PHP_EOL;

        if (!$mod['valid'])
        {
            if ($mod['enabled'])
                $failures++;
            else
                $warnings++;
        }
    }

    echo PHP_EOL . count($mods) . ' mod(s) installed, ' . $failures . ' failure(s), ' . $warnings . ' warning(s).' . PHP_EOL;

    return $failures > 0 ? 1 : 0;
}

function Health(array $config): int
{
    $failures = 0;
    $warnings = 0;
    $driver = ConfigDriver($config);

    $report = static function (string $status, string $label, string $detail = '') use (&$failures, &$warnings): void {
        echo '[' . $status . '] ' . $label . ($detail !== '' ? ' - ' . $detail : '') . PHP_EOL;

        if ($status === 'FAIL')
            $failures++;
        elseif ($status === 'WARN')
            $warnings++;
    };

    if (version_compare(PHP_VERSION, '8.0.0', '>='))
        $report('OK', 'PHP version', PHP_VERSION);
    else
        $report('FAIL', 'PHP version', PHP_VERSION . ' (8.0+ required)');

    $extensions = ['mbstring', 'fileinfo', 'json', $driver === 'sqlite' ? 'pdo_sqlite' : 'mysqli'];

    foreach ($extensions as $extension)
    {
        if (extension_loaded($extension))
            $report('OK', 'Extension: ' . $extension);
        else
            $report('FAIL', 'Extension: ' . $extension, 'missing');
    }

    if (is_file(BB_ROOT . '/app/config.php'))
        $report('OK', 'Configuration file');
    else
        $report('FAIL', 'Configuration file', 'app/config.php is missing');

    $report('OK', 'Database driver', $driver);

    if (is_file(BB_ROOT . '/app/install/lock'))
        $report('OK', 'Installer lock');
    else
        $report('WARN', 'Installer lock', 'app/install/lock is missing');

    foreach (['attachments', 'mail', 'logs', 'backups'] as $directory)
    {
        $path = BB_ROOT . '/app/storage/' . $directory;

        if (is_dir($path) && is_writable($path))
            $report('OK', 'Writable: app/storage/' . $directory);
        elseif (is_dir($path))
            $report('WARN', 'Writable: app/storage/' . $directory, 'directory is not writable');
        else
            $report('WARN', 'Writable: app/storage/' . $directory, 'directory is missing');
    }

    try
    {
        if ($driver === 'sqlite')
        {
            $sqlitePath = Database::SqlitePath($config);

            if (!is_file($sqlitePath))
                throw new RuntimeException('SQLite database file is missing: ' . $sqlitePath);

            $sqliteDirectory = dirname($sqlitePath);
            $report(is_writable($sqliteDirectory) ? 'OK' : 'WARN', 'SQLite database directory', is_writable($sqliteDirectory) ? 'writable' : $sqliteDirectory . ' is not writable');

            if (!is_writable($sqlitePath))
                $report('WARN', 'SQLite database file', $sqlitePath . ' is not writable');

            $db = Database::FromConfig($config);
            $report('OK', 'Database connection', (string) ($config['path'] ?? $sqlitePath));
        }
        else
        {
            $db = Database::FromConfig($config);
            $report('OK', 'Database connection', (string) $config['name']);
        }

        $required = Schema::TableNames();
        $missing = [];

        foreach ($required as $table)
        {
            if (!$db->TableExists($table))
                $missing[] = $table;
        }

        if (empty($missing))
            $report('OK', 'Core tables', count($required) . ' present');
        else
            $report('FAIL', 'Core tables', 'missing: ' . implode(', ', $missing));

        $missingColumns = [];
        $columnGroups = [
            'bit_settings' => ['forum_locale', 'forum_timezone'],
            'bit_accounts' => ['locale', 'timezone', 'notify_replies', 'notify_mentions', 'notify_reactions'],
        ];

        foreach ($columnGroups as $table => $columns)
        {
            foreach ($columns as $column)
            {
                if (!$db->ColumnExists($table, $column))
                    $missingColumns[] = $table . '.' . $column;
            }
        }

        if (empty($missingColumns))
            $report('OK', 'Locale, timezone, and notification columns');
        else
            $report('FAIL', 'Locale, timezone, and notification columns', 'missing: ' . implode(', ', $missingColumns) . ' (reload the site to apply pending migrations)');

        if ($driver === 'sqlite')
        {
            $fkRow = $db->Query('PRAGMA foreign_keys')->FetchArray();
            $foreignKeys = (int) (array_values($fkRow)[0] ?? 0);
            $report($foreignKeys === 1 ? 'OK' : 'WARN', 'SQLite foreign keys', $foreignKeys === 1 ? 'enabled' : 'disabled');

            $journalRow = $db->Query('PRAGMA journal_mode')->FetchArray();
            $journal = strtolower((string) (array_values($journalRow)[0] ?? ''));
            $report($journal === 'wal' ? 'OK' : 'WARN', 'SQLite journal mode', $journal !== '' ? $journal : 'unknown');
        }

        $db->Close();
    }
    catch (Throwable $e)
    {
        $report('FAIL', 'Database connection', $e->getMessage());
    }

    echo PHP_EOL . ($failures > 0 ? 'Health check failed.' : 'Health check passed.') . PHP_EOL;
    echo $failures . ' failure(s), ' . $warnings . ' warning(s).' . PHP_EOL;

    if ($failures > 0)
        Log::Warning('Health check failed', ['failures' => $failures, 'warnings' => $warnings]);

    return $failures > 0 ? 1 : 0;
}

function SameFilePath(string $first, string $second): bool
{
    $firstReal = realpath($first);
    $secondReal = realpath($second);

    if ($firstReal === false || $secondReal === false)
        return false;

    $firstReal = str_replace('\\', '/', $firstReal);
    $secondReal = str_replace('\\', '/', $secondReal);

    if (DIRECTORY_SEPARATOR === '\\')
        return strcasecmp($firstReal, $secondReal) === 0;

    return $firstReal === $secondReal;
}

function QuoteIdentifier(string $identifier): string
{
    $quote = chr(96);

    return $quote . str_replace($quote, $quote . $quote, $identifier) . $quote;
}

function SqlValue(mysqli $db, mixed $value): string
{
    if ($value === null)
        return 'NULL';

    return "'" . $db->real_escape_string((string) $value) . "'";
}

function Fail(string $message): void
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
