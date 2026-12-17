<?php

declare(strict_types=1);

use App\Classes\Database;
use App\Classes\Database\MySqlDriver;
use App\Classes\DatabaseException;
use App\Classes\LoginProviders;
use App\Classes\LoginThrottle;
use App\Classes\Migrator;
use App\Classes\Schema;
use App\Classes\Timezone;
use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\AttachmentController;
use App\Forum\Controllers\AuditController;
use App\Forum\Controllers\BanController;
use App\Forum\Controllers\CategoryController;
use App\Forum\Controllers\ForumController;
use App\Forum\Controllers\ForumSubscriptionController;
use App\Forum\Controllers\MailController;
use App\Forum\Controllers\NotificationController;
use App\Forum\Controllers\PostController;
use App\Forum\Controllers\PrefixController;
use App\Forum\Controllers\RankController;
use App\Forum\Controllers\RegistrationController;
use App\Forum\Controllers\ReportController;
use App\Forum\Controllers\SubForumController;
use App\Forum\Controllers\SubscriptionController;
use App\Forum\Controllers\ThreadController;
use App\Forum\Controllers\ThreadReadController;

require_once dirname(__DIR__) . '/auto_loader.php';

$failed = 0;
$sqliteCleanupFiles = [];
$tempMigrationFile = null;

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

function expectDatabaseException(callable $callback, string $message): void
{
    try
    {
        $callback();
        check(false, $message);
    }
    catch (DatabaseException $e)
    {
        check(true, $message);
    }
    catch (Throwable $e)
    {
        check(false, $message . ' (got ' . get_class($e) . ': ' . $e->getMessage() . ')');
    }
}

function registerSqlitePath(string $relativePath): string
{
    global $sqliteCleanupFiles;

    $fullPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath);

    foreach ([$fullPath, $fullPath . '-wal', $fullPath . '-shm', $fullPath . '-journal'] as $file)
        $sqliteCleanupFiles[] = $file;

    return $fullPath;
}

function cleanupSqliteFiles(): void
{
    global $sqliteCleanupFiles;

    foreach (array_unique($sqliteCleanupFiles) as $file)
    {
        if (is_file($file))
            @unlink($file);
    }
}

function createAllControllerTables(Database $db): void
{
    Schema::CreateTable($db, 'bit_settings');
    CategoryController::CreateTable($db);
    ForumController::CreateTable($db);
    SubForumController::CreateTable($db);
    RankController::CreateTable($db);
    AccountController::CreateTable($db);
    MailController::CreateTable($db);
    BanController::CreateTable($db);
    LoginThrottle::CreateTable($db);
    RegistrationController::CreateTable($db);
    LoginProviders::CreateTable($db);
    ThreadController::CreateTable($db);
    PostController::CreateTable($db);
    AttachmentController::CreateTable($db);
    NotificationController::CreateTable($db);
    SubscriptionController::CreateTable($db);
    ReportController::CreateTable($db);
    AuditController::CreateTable($db);
    ForumSubscriptionController::CreateTable($db);
    ThreadReadController::CreateTable($db);
    PrefixController::CreateTable($db);
}

function verifySchemaTables(string $label, Database $db, bool $includeMigrations = true): void
{
    foreach (Schema::TableNames() as $table)
    {
        if ($table === 'bit_migrations' && !$includeMigrations)
            continue;

        check($db->TableExists($table), $label . ': table exists ' . $table);
    }

    check($db->ColumnExists('bit_accounts', 'is_system'), $label . ': account columns exist');
    check($db->ColumnExists('bit_threads', 'thread_edited_timestamp'), $label . ': thread columns exist');
    check($db->IndexExists('bit_accounts', 'uniq_accounts_username'), $label . ': unique account index exists');
    check($db->IndexExists('bit_posts', 'posts_thread'), $label . ': post index exists');
    check($db->ConstraintExists('bit_accounts', 'fk_accounts_rank'), $label . ': account rank foreign key exists');
    check($db->ConstraintExists('bit_settings', 'chk_settings_single_row'), $label . ': settings single-row check exists');
}

function withMySqlTestDatabase(array $config, callable $callback): void
{
    $name = 'bb_schema_test_' . bin2hex(random_bytes(5));
    $admin = new MySqlDriver($config['host'], $config['user'], $config['pass']);

    try
    {
        $admin->Query('CREATE DATABASE ' . $name);
    }
    finally
    {
        $admin->Close();
    }

    $db = null;

    try
    {
        $db = Database::FromConfig([
            'driver' => 'mysql',
            'host' => $config['host'],
            'user' => $config['user'],
            'pass' => $config['pass'],
            'name' => $name,
        ]);
        $callback($db, $name);
    }
    finally
    {
        if ($db instanceof Database)
        {
            try
            {
                $db->Close();
            }
            catch (Throwable $ignored)
            {
            }
        }

        $dropper = new MySqlDriver($config['host'], $config['user'], $config['pass']);

        try
        {
            $dropper->Query('DROP DATABASE IF EXISTS ' . $name);
        }
        catch (Throwable $ignored)
        {
        }
        finally
        {
            $dropper->Close();
        }
    }
}

function testControllerTablesMySql(array $config): void
{
    global $testMigrationVersion;

    withMySqlTestDatabase($config, static function (Database $db) use ($testMigrationVersion): void {
        createAllControllerTables($db);
        verifySchemaTables('mysql controllers', $db, false);

        $timestampColumns = $db->Query(
            "SELECT table_name, column_name, data_type FROM information_schema.COLUMNS
                WHERE table_schema = DATABASE() AND data_type IN ('timestamp', 'datetime')"
        )->FetchAll();
        $datetimeColumns = array_values(array_filter(
            $timestampColumns,
            static fn (array $row): bool => strtolower((string) $row['data_type']) === 'datetime'
        ));
        check(count($timestampColumns) > 0, 'mysql controllers: schema includes timestamp columns');
        check(count($datetimeColumns) === 0, 'mysql controllers: all timestamp columns use TIMESTAMP');

        // Fresh installer migrations expect at least one rank when adding FKs.
        $db->Query(
            'INSERT INTO bit_ranks (id, rank_name, rank_format, rank_flags, rank_position) VALUES (?, ?, ?, ?, ?)',
            1,
            'Admin',
            '{username}',
            0,
            100
        );

        $ran = Migrator::Run($db);
        $versions = array_column($ran, 'version');
        check(in_array(22, $versions, true), 'mysql controllers: migration 22 runs');
        check(in_array($testMigrationVersion, $versions, true), 'mysql controllers: test migration runs');
        check(Migrator::Run($db) === [], 'mysql controllers: second migration run is skipped');
        verifySchemaTables('mysql controllers after migrations', $db, true);

        $probe = (int) $db->Query('SELECT COUNT(*) AS total FROM bit_step3_migration_probe')->FetchArray()['total'];
        check($probe === 1, 'mysql controllers: test migration side effect ran exactly once');

        $counts = $db->Query('SELECT COUNT(*) AS total FROM bit_migrations')->FetchArray();
        check((int) ($counts['total'] ?? 0) === $testMigrationVersion, 'mysql controllers: all migrations are recorded');
    });
}

function testControllerTablesSqlite(string $relativePath, string $fullPath): void
{
    global $testMigrationVersion;

    $db = Database::FromConfig(['driver' => 'sqlite', 'path' => $relativePath]);

    try
    {
        createAllControllerTables($db);
        verifySchemaTables('sqlite controllers', $db, false);

        $ran = Migrator::Run($db);
        $versions = array_column($ran, 'version');
        check(count($versions) === $testMigrationVersion, 'sqlite controllers: fresh baseline records 1-21 and runs later migrations');
        check(in_array(21, $versions, true) && in_array(22, $versions, true) && in_array($testMigrationVersion, $versions, true), 'sqlite controllers: baseline and new migrations are reported');
        check(Migrator::Run($db) === [], 'sqlite controllers: second migration run is skipped');
        verifySchemaTables('sqlite controllers after migrations', $db, true);

        $probe = (int) $db->Query('SELECT COUNT(*) AS total FROM bit_step3_migration_probe')->FetchArray()['total'];
        check($probe === 1, 'sqlite controllers: test migration side effect ran exactly once');
        check($db->Close() === true, 'sqlite controllers: connection closes cleanly');
    }
    finally
    {
        try
        {
            $db->Close();
        }
        catch (Throwable $ignored)
        {
        }

        foreach ([$fullPath, $fullPath . '-wal', $fullPath . '-shm', $fullPath . '-journal'] as $file)
        {
            if (is_file($file))
                @unlink($file);
        }
    }
}

function testSqliteFreshBaseline(string $relativePath, string $fullPath): void
{
    global $testMigrationVersion;

    $db = Database::FromConfig(['driver' => 'sqlite', 'path' => $relativePath]);

    try
    {
        check(Migrator::SQLITE_BASELINE_VERSION === 21, 'sqlite baseline version is 21');

        $ran = Migrator::Run($db);
        $versions = array_column($ran, 'version');
        check(count($versions) === $testMigrationVersion, 'sqlite fresh baseline: all migrations are reported as applied');
        check(in_array(1, $versions, true) && in_array(21, $versions, true), 'sqlite fresh baseline: legacy migrations 1-21 recorded without replay');
        check(in_array(22, $versions, true) && in_array($testMigrationVersion, $versions, true), 'sqlite fresh baseline: migrations after baseline run');
        verifySchemaTables('sqlite fresh baseline', $db, true);

        $fkRow = $db->Query('PRAGMA foreign_keys')->FetchArray();
        check((int) array_values($fkRow)[0] === 1, 'sqlite fresh baseline: foreign keys remain enabled');
        $journalRow = $db->Query('PRAGMA journal_mode')->FetchArray();
        check(strtolower((string) array_values($journalRow)[0]) === 'wal', 'sqlite fresh baseline: WAL mode remains enabled');

        $migrationCount = $db->Query('SELECT COUNT(*) AS total FROM bit_migrations')->FetchArray();
        check((int) ($migrationCount['total'] ?? 0) === $testMigrationVersion, 'sqlite fresh baseline: all migrations are recorded');
        $baselineRow = $db->Query('SELECT applied_at FROM bit_migrations WHERE version = ?', 21)->FetchArray();
        check(!empty($baselineRow['applied_at']), 'sqlite fresh baseline: baseline row has applied_at timestamp');

        $db->Query('INSERT INTO bit_login_attempts (ip, identifier) VALUES (?, ?)', '127.0.0.1', 'utc-probe');
        $attempt = $db->Query('SELECT attempted_at FROM bit_login_attempts WHERE identifier = ? LIMIT 1', 'utc-probe')->FetchArray();
        $attemptValue = (string) ($attempt['attempted_at'] ?? '');
        $parsedAttempt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $attemptValue, new DateTimeZone('UTC'));
        check(
            $parsedAttempt instanceof DateTimeImmutable && abs($parsedAttempt->getTimestamp() - time()) <= 10,
            'sqlite fresh baseline: default CURRENT_TIMESTAMP stores UTC'
        );

        check(Migrator::Run($db) === [], 'sqlite fresh baseline: second migration run is skipped');
        $probe = (int) $db->Query('SELECT COUNT(*) AS total FROM bit_step3_migration_probe')->FetchArray()['total'];
        check($probe === 1, 'sqlite fresh baseline: test migration side effect ran exactly once');

        $db->Close();
    }
    finally
    {
        try
        {
            $db->Close();
        }
        catch (Throwable $ignored)
        {
        }

        foreach ([$fullPath, $fullPath . '-wal', $fullPath . '-shm', $fullPath . '-journal'] as $file)
        {
            if (is_file($file))
                @unlink($file);
        }
    }
}

function testSqliteForeignKeysAndTriggers(string $relativePath, string $fullPath): void
{
    $db = Database::FromConfig(['driver' => 'sqlite', 'path' => $relativePath]);

    try
    {
        Schema::CreateCurrentSchema($db);

        $db->Query('INSERT INTO bit_ranks (id, rank_name, rank_format, rank_flags) VALUES (?, ?, ?, ?)', 1, 'Admin', '{username}', 0);
        $db->Query(
            'INSERT INTO bit_categories (id, category_name, category_desc, category_icon, category_position) VALUES (?, ?, ?, ?, ?)',
            1,
            'General',
            'General talk',
            'forum',
            0
        );
        $db->Query(
            'INSERT INTO bit_forums (id, category_id, forum_name, forum_desc, forum_icon, forum_position, is_locked) VALUES (?, ?, ?, ?, ?, ?, ?)',
            1,
            1,
            'News',
            'News forum',
            'megaphone',
            0,
            0
        );
        $db->Query(
            'INSERT INTO bit_accounts (id, username, pass, email, rank_id) VALUES (?, ?, ?, ?, ?)',
            1,
            'alice',
            'hash',
            'alice@example.test',
            1
        );
        $db->Query(
            'INSERT INTO bit_accounts (id, username, pass, email, rank_id) VALUES (?, ?, ?, ?, ?)',
            2,
            'bob',
            'hash',
            'bob@example.test',
            1
        );
        $db->Query(
            'INSERT INTO bit_threads (id, user_id, thread_title, thread_content, forum_id, subforum_id, thread_edited_timestamp) VALUES (?, ?, ?, ?, ?, ?, ?)',
            1,
            1,
            'Initial title',
            'Initial content',
            1,
            -1,
            '2020-01-01 00:00:00'
        );
        $db->Query(
            'INSERT INTO bit_posts (id, user_id, thread_id, post_content, post_edited_timestamp) VALUES (?, ?, ?, ?, ?)',
            1,
            1,
            1,
            'Initial post',
            '2020-01-01 00:00:00'
        );
        $db->Query('INSERT INTO bit_posts_likes (user_id, post_id) VALUES (?, ?)', 1, 1);
        $db->Query('INSERT INTO bit_threads_likes (user_id, thread_id) VALUES (?, ?)', 1, 1);
        $db->Query('INSERT INTO bit_thread_subscriptions (user_id, thread_id) VALUES (?, ?)', 1, 1);
        $db->Query(
            'INSERT INTO bit_thread_reads (user_id, thread_id, last_read_post_id, updated_at) VALUES (?, ?, ?, ?)',
            1,
            1,
            0,
            '2020-01-01 00:00:00'
        );
        $db->Query(
            'INSERT INTO bit_reports (reporter_id, thread_id, reason, details) VALUES (?, ?, ?, ?)',
            1,
            1,
            'spam',
            'Probe report'
        );
        $db->Query(
            'INSERT INTO bit_attachments (user_id, original_name, stored_path, mime_type, extension) VALUES (?, ?, ?, ?, ?)',
            1,
            'file.txt',
            'storage/file.txt',
            'text/plain',
            'txt'
        );
        $db->Query(
            'INSERT INTO bit_user_bans (user_id, issued_by, reason) VALUES (?, ?, ?)',
            2,
            1,
            'Probe ban'
        );

        expectDatabaseException(
            static fn () => $db->Query('INSERT INTO bit_posts (user_id, thread_id, post_content) VALUES (?, ?, ?)', 999, 1, 'bad'),
            'sqlite schema: foreign keys reject invalid child rows'
        );
        expectDatabaseException(
            static fn () => $db->Query('DELETE FROM bit_ranks WHERE id = ?', 1),
            'sqlite schema: ON DELETE RESTRICT blocks deleting referenced rank'
        );

        $db->Query('UPDATE bit_threads SET thread_title = ? WHERE id = ?', 'Updated title', 1);
        $threadRow = $db->Query('SELECT thread_edited_timestamp FROM bit_threads WHERE id = ?', 1)->FetchArray();
        check(($threadRow['thread_edited_timestamp'] ?? '2020-01-01 00:00:00') !== '2020-01-01 00:00:00', 'sqlite schema: thread ON UPDATE trigger refreshes edited timestamp');

        $db->Query('UPDATE bit_posts SET post_content = ? WHERE id = ?', 'Updated post', 1);
        $postRow = $db->Query('SELECT post_edited_timestamp FROM bit_posts WHERE id = ?', 1)->FetchArray();
        check(($postRow['post_edited_timestamp'] ?? '2020-01-01 00:00:00') !== '2020-01-01 00:00:00', 'sqlite schema: post ON UPDATE trigger refreshes edited timestamp');

        $db->Query('UPDATE bit_thread_reads SET last_read_post_id = ? WHERE user_id = ? AND thread_id = ?', 1, 1, 1);
        $readRow = $db->Query('SELECT updated_at FROM bit_thread_reads WHERE user_id = ? AND thread_id = ?', 1, 1)->FetchArray();
        check(($readRow['updated_at'] ?? '2020-01-01 00:00:00') !== '2020-01-01 00:00:00', 'sqlite schema: thread_reads ON UPDATE trigger refreshes timestamp');

        $db->Query('DELETE FROM bit_threads WHERE id = ?', 1);

        foreach ([
            'bit_posts',
            'bit_posts_likes',
            'bit_threads_likes',
            'bit_thread_subscriptions',
            'bit_thread_reads',
            'bit_reports',
        ] as $table)
        {
            $row = $db->Query('SELECT COUNT(*) AS total FROM ' . $table)->FetchArray();
            check((int) ($row['total'] ?? 0) === 0, 'sqlite schema: thread delete cascades ' . $table);
        }

        $db->Query('DELETE FROM bit_accounts WHERE id = ?', 1);
        $attachment = $db->Query('SELECT COUNT(*) AS total FROM bit_attachments')->FetchArray();
        check((int) ($attachment['total'] ?? 0) === 0, 'sqlite schema: account delete cascades attachments');
        $ban = $db->Query('SELECT issued_by FROM bit_user_bans WHERE user_id = ? LIMIT 1', 2)->FetchArray();
        check(array_key_exists('issued_by', $ban) && $ban['issued_by'] === null, 'sqlite schema: account delete sets ban issuer to NULL');

        $db->Query('DELETE FROM bit_accounts WHERE id = ?', 2);
        $banCount = $db->Query('SELECT COUNT(*) AS total FROM bit_user_bans')->FetchArray();
        check((int) ($banCount['total'] ?? 0) === 0, 'sqlite schema: account delete cascades user bans');

        check($db->Close() === true, 'sqlite schema: FK test connection closes cleanly');
    }
    finally
    {
        try
        {
            $db->Close();
        }
        catch (Throwable $ignored)
        {
        }

        foreach ([$fullPath, $fullPath . '-wal', $fullPath . '-shm', $fullPath . '-journal'] as $file)
        {
            if (is_file($file))
                @unlink($file);
        }
    }
}

function testMySqlUtcConversionFixture(array $config): void
{
    withMySqlTestDatabase($config, static function (Database $db, string $dbName) use ($config): void {
        Schema::CreateCurrentSchema($db);

        // Simulate a legacy row written while MySQL's session timezone was +02:00.
        $raw = new mysqli($config['host'], $config['user'], $config['pass'], $dbName);

        try
        {
            $raw->query("SET time_zone = '+02:00'");
            $raw->query("INSERT INTO bit_login_attempts (ip, identifier, attempted_at) VALUES ('legacy-ip', 'legacy-user', '2026-07-15 12:00:00')");
        }
        finally
        {
            $raw->close();
        }

        $timestampBefore = (string) $db->Query(
            "SELECT attempted_at FROM bit_login_attempts WHERE identifier = 'legacy-user' LIMIT 1"
        )->FetchArray()['attempted_at'];
        check($timestampBefore === '2026-07-15 10:00:00', 'mysql fixture: legacy TIMESTAMP is read as UTC through the new session');

        // Simulate a legacy DATETIME column containing old local wall-clock values.
        $db->Query('ALTER TABLE bit_audit_log MODIFY created_at DATETIME NOT NULL');
        $db->Query('INSERT INTO bit_audit_log (action, created_at) VALUES (?, ?)', 'probe-summer', '2026-07-15 12:00:00');
        $db->Query('INSERT INTO bit_audit_log (action, created_at) VALUES (?, ?)', 'probe-winter', '2026-01-15 12:00:00');

        $migration = require dirname(__DIR__) . '/app/migrations/022_convert_timestamps_to_utc.php';
        check(($migration['version'] ?? 0) === 22 && is_callable($migration['up'] ?? null), 'mysql fixture: migration 22 file is valid');

        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');

        try
        {
            ($migration['up'])($db);
        }
        finally
        {
            date_default_timezone_set($previousTimezone);
        }

        $values = [];

        foreach ($db->Query('SELECT action, created_at FROM bit_audit_log ORDER BY action ASC')->FetchAll() as $row)
            $values[(string) $row['action']] = (string) $row['created_at'];

        check(($values['probe-summer'] ?? '') === '2026-07-15 10:00:00', 'mysql fixture: summer DATETIME converts from CEST to UTC');
        check(($values['probe-winter'] ?? '') === '2026-01-15 11:00:00', 'mysql fixture: winter DATETIME converts from CET to UTC');

        $meta = $db->Query(
            "SELECT DATA_TYPE AS data_type FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bit_audit_log' AND COLUMN_NAME = 'created_at'"
        )->FetchArray();
        check(strtolower((string) ($meta['data_type'] ?? '')) === 'timestamp', 'mysql fixture: legacy DATETIME column is normalized to TIMESTAMP');

        $timestampAfter = (string) $db->Query(
            "SELECT attempted_at FROM bit_login_attempts WHERE identifier = 'legacy-user' LIMIT 1"
        )->FetchArray()['attempted_at'];
        check($timestampAfter === $timestampBefore, 'mysql fixture: migration does not rewrite existing TIMESTAMP values');

        date_default_timezone_set('Europe/Berlin');

        try
        {
            ($migration['up'])($db);
        }
        finally
        {
            date_default_timezone_set($previousTimezone);
        }

        $valuesAfter = [];

        foreach ($db->Query('SELECT action, created_at FROM bit_audit_log ORDER BY action ASC')->FetchAll() as $row)
            $valuesAfter[(string) $row['action']] = (string) $row['created_at'];

        check($valuesAfter === $values, 'mysql fixture: migration 22 is idempotent on rerun');
    });
}

$suffix = bin2hex(random_bytes(4));
$latestRealMigration = 0;

foreach (glob(dirname(__DIR__) . '/app/migrations/[0-9][0-9][0-9]_*.php') ?: [] as $existingMigration)
    $latestRealMigration = max($latestRealMigration, (int) substr(basename($existingMigration), 0, 3));

$testMigrationVersion = $latestRealMigration + 1;

// Write a temporary sequential migration before Migrator loads its file cache.
$tempMigrationFile = dirname(__DIR__) . '/app/migrations/' . sprintf('%03d', $testMigrationVersion) . '_step3_test_' . $suffix . '.php';
$tempMigrationCode = <<<'PHP'
<?php

return [
    'version' => __VERSION__,
    'name' => 'step 3 test migration',
    'up' => static function (\App\Classes\Database $db): void {
        if ($db->Driver() === 'sqlite')
            $db->Query('CREATE TABLE IF NOT EXISTS bit_step3_migration_probe (id INTEGER PRIMARY KEY)');
        else
            $db->Query('CREATE TABLE IF NOT EXISTS bit_step3_migration_probe (id INT NOT NULL PRIMARY KEY)');

        $db->Query('INSERT INTO bit_step3_migration_probe (id) VALUES (?)', 1);
    },
];
PHP;
$tempMigrationCode = str_replace('__VERSION__', (string) $testMigrationVersion, $tempMigrationCode);
file_put_contents($tempMigrationFile, $tempMigrationCode . PHP_EOL);

register_shutdown_function(static function () use (&$tempMigrationFile): void {
    if (is_string($tempMigrationFile) && is_file($tempMigrationFile))
        @unlink($tempMigrationFile);

    cleanupSqliteFiles();
});

try
{
    require dirname(__DIR__) . '/app/config.php';
    check(isset($config) && is_array($config), 'app config is available');

    testControllerTablesMySql($config);

    $relative = 'app/storage/bb_schema_controllers_' . $suffix . '.sqlite';
    $full = registerSqlitePath($relative);
    check(!is_file($full), 'sqlite controllers: fresh test database file does not exist');
    testControllerTablesSqlite($relative, $full);

    $relative = 'app/storage/bb_schema_baseline_' . $suffix . '.sqlite';
    $full = registerSqlitePath($relative);
    testSqliteFreshBaseline($relative, $full);

    $relative = 'app/storage/bb_schema_fk_' . $suffix . '.sqlite';
    $full = registerSqlitePath($relative);
    testSqliteForeignKeysAndTriggers($relative, $full);

    testMySqlUtcConversionFixture($config);
}
finally
{
    if (is_file($tempMigrationFile))
        @unlink($tempMigrationFile);

    cleanupSqliteFiles();
}

if ($failed > 0)
{
    fwrite(STDERR, $failed . ' test(s) failed.' . PHP_EOL);
    exit(1);
}

echo PHP_EOL . 'All database schema tests passed.' . PHP_EOL;
exit(0);
