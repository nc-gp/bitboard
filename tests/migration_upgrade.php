<?php

declare(strict_types=1);

use App\Classes\Database;
use App\Classes\Migrator;
use App\Classes\Schema;
use App\Classes\Timezone;

require_once dirname(__DIR__) . '/auto_loader.php';

$failed = 0;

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

$suffix = bin2hex(random_bytes(4));
$latest = 0;
$baselineMigrations = [];

foreach (glob(dirname(__DIR__) . '/app/migrations/[0-9][0-9][0-9]_*.php') ?: [] as $existingMigration)
{
    $version = (int) substr(basename($existingMigration), 0, 3);
    $migration = require $existingMigration;
    $latest = max($latest, $version);
    $baselineMigrations[$version] = (string) ($migration['name'] ?? '');
}

ksort($baselineMigrations);
$upgradeVersion = $latest + 1;
// Work on a copy of the migrations: a running forum applies whatever it finds in app/migrations.
$tempMigrationDir = sys_get_temp_dir() . '/bb_migrations_' . $suffix;
mkdir($tempMigrationDir, 0700);

foreach (glob(dirname(__DIR__) . '/app/migrations/[0-9][0-9][0-9]_*.php') ?: [] as $existingMigration)
    copy($existingMigration, $tempMigrationDir . '/' . basename($existingMigration));

Migrator::UseDirectory($tempMigrationDir);

$tempMigrationFile = $tempMigrationDir . '/' . sprintf('%03d', $upgradeVersion) . '_upgrade_test_' . $suffix . '.php';
$migrationCode = <<<'PHP'
<?php

return [
    'version' => __VERSION__,
    'name' => 'upgrade migration test',
    'up' => static function (\App\Classes\Database $db): void {
        if (!$db->ColumnExists('bit_settings', 'upgrade_probe'))
            $db->Query("ALTER TABLE bit_settings ADD COLUMN upgrade_probe TEXT NOT NULL DEFAULT ''");

        $db->Query("UPDATE bit_settings SET upgrade_probe = ? WHERE settings_key = 'core'", 'upgraded');
    },
];
PHP;
file_put_contents($tempMigrationFile, str_replace('__VERSION__', (string) $upgradeVersion, $migrationCode) . PHP_EOL);

$relativePath = 'app/storage/bb_upgrade_test_' . $suffix . '.sqlite';
$fullPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
$cleanupFiles = [$fullPath, $fullPath . '-wal', $fullPath . '-shm', $fullPath . '-journal'];
$cleanup = static function () use ($cleanupFiles, $tempMigrationDir): void {
    foreach ($cleanupFiles as $file)
    {
        if (is_file($file))
            @unlink($file);
    }

    foreach (glob($tempMigrationDir . '/*.php') ?: [] as $file)
        @unlink($file);

    if (is_dir($tempMigrationDir))
        @rmdir($tempMigrationDir);
};
register_shutdown_function($cleanup);

$db = null;

try
{
    // Build an existing baseline installation: schema + baseline migration row
    // + existing data, then apply the pending upgrade migration to it.
    $db = Database::FromConfig(['driver' => 'sqlite', 'path' => $relativePath]);
    Schema::CreateCurrentSchema($db);

    check(!$db->ColumnExists('bit_settings', 'upgrade_probe'), 'upgrade: baseline has no pending migration column');

    $baselineAppliedAt = Timezone::StorageTimestamp(time() - 120);
    $db->Query(
        "INSERT INTO bit_settings
            (settings_key, forum_name, forum_description, forum_online, forum_online_msg, forum_theme, forum_locale, forum_timezone, forum_force_login, forum_credits)
            VALUES ('core', ?, ?, ?, ?, 'default', 'en', 'UTC', 0, 1)",
        'Upgrade Test Forum',
        'Existing baseline data',
        1,
        'Back soon.'
    );
    foreach ($baselineMigrations as $baselineVersion => $baselineName)
        $db->Query('INSERT INTO bit_migrations (version, name, applied_at) VALUES (?, ?, ?)', $baselineVersion, $baselineName, $baselineAppliedAt);

    check(Migrator::LatestVersion() === $upgradeVersion, 'upgrade: pending migration file is discovered');
    $ran = Migrator::Run($db);
    $ranVersions = array_column($ran, 'version');
    check($ranVersions === [$upgradeVersion], 'upgrade: only the pending migration runs');
    check($db->ColumnExists('bit_settings', 'upgrade_probe'), 'upgrade: migration adds its schema change to the existing baseline');

    $settings = $db->Query("SELECT forum_name, upgrade_probe FROM bit_settings WHERE settings_key = 'core'")->FetchArray();
    check(($settings['forum_name'] ?? '') === 'Upgrade Test Forum', 'upgrade: existing data is preserved');
    check(($settings['upgrade_probe'] ?? '') === 'upgraded', 'upgrade: migration backfill updates existing rows');

    $expectedApplied = count($baselineMigrations) + 1;
    $applied = $db->Query('SELECT version, name, applied_at FROM bit_migrations ORDER BY version ASC')->FetchAll();
    $lastApplied = $applied[$expectedApplied - 1] ?? [];
    check(count($applied) === $expectedApplied && (int) ($applied[0]['version'] ?? 0) === 1 && (int) ($lastApplied['version'] ?? 0) === $upgradeVersion, 'upgrade: baseline and new migration are recorded');
    check((string) ($applied[0]['applied_at'] ?? '') === $baselineAppliedAt, 'upgrade: baseline migration metadata is preserved');

    $status = Migrator::Status($db);
    $lastStatus = $status[$expectedApplied - 1] ?? [];
    check(count($status) === $expectedApplied && !empty($lastStatus['applied_at']), 'upgrade: status lists applied migration metadata');
    check(Migrator::Run($db) === [], 'upgrade: rerun skips already applied migrations');

    // An installation from before flood control gets the columns and table.
    foreach (['flood_post_delay', 'flood_search_delay', 'flood_report_delay'] as $column)
        $db->Query('ALTER TABLE bit_settings DROP COLUMN ' . $column);

    $db->Query('DROP TABLE bit_flood_control');
    $db->Query('DELETE FROM bit_migrations WHERE version = 3');
    check(array_column(Migrator::Run($db), 'version') === [3], 'upgrade: flood control migration runs on an older database');
    $flood = $db->Query('SELECT flood_post_delay, flood_search_delay, flood_report_delay FROM bit_settings')->FetchArray();
    check(array_map('intval', array_values($flood)) === [15, 5, 30] && $db->TableExists('bit_flood_control'), 'upgrade: flood control defaults and table are added');

    // An installation from before SMTP support gets its settings.
    foreach (['smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username'] as $column)
        $db->Query('ALTER TABLE bit_settings DROP COLUMN ' . $column);

    $db->Query('DELETE FROM bit_migrations WHERE version = 4');
    check(array_column(Migrator::Run($db), 'version') === [4], 'upgrade: SMTP migration runs on an older database');
    $smtp = $db->Query('SELECT smtp_host, smtp_port, smtp_encryption, smtp_username FROM bit_settings')->FetchArray();
    check(array_map('strval', array_values($smtp)) === ['', '587', 'tls', ''], 'upgrade: SMTP defaults are added');

    // An installation from before the activation setting keeps requiring activation.
    $db->Query('ALTER TABLE bit_settings DROP COLUMN registration_email_activation');
    $db->Query('DELETE FROM bit_migrations WHERE version = 5');
    check(array_column(Migrator::Run($db), 'version') === [5], 'upgrade: email activation migration runs on an older database');
    $activation = $db->Query('SELECT registration_email_activation FROM bit_settings')->FetchArray();
    check((int) $activation['registration_email_activation'] === 1, 'upgrade: email activation stays required');

    // An installation from before address bans gets the table.
    $db->Query('DROP TABLE bit_address_bans');
    $db->Query('DELETE FROM bit_migrations WHERE version = 6');
    check(array_column(Migrator::Run($db), 'version') === [6], 'upgrade: address ban migration runs on an older database');
    check($db->TableExists('bit_address_bans'), 'upgrade: address ban table is added');

    // An installation from before post approval gets the queue, with approval off.
    $db->Query('DROP TABLE bit_pending_posts');
    $db->Query('ALTER TABLE bit_ranks DROP COLUMN rank_approval_posts');
    $db->Query('ALTER TABLE bit_attachments DROP COLUMN pending_id');
    $db->Query('DELETE FROM bit_migrations WHERE version = 7');
    check(array_column(Migrator::Run($db), 'version') === [7], 'upgrade: post approval migration runs on an older database');
    check($db->TableExists('bit_pending_posts') && $db->ColumnExists('bit_attachments', 'pending_id'), 'upgrade: approval queue is added');
    check((int) $db->Query('SELECT COUNT(*) AS total FROM bit_ranks WHERE rank_approval_posts <> 0')->FetchArray()['total'] === 0, 'upgrade: post approval stays off');

    // Existing ranks keep posting links after the permission is added.
    $db->Query('INSERT INTO bit_ranks (rank_name, rank_format, rank_flags) VALUES (?, ?, ?)', 'Upgrade member', '{username}', 5);
    $db->Query('INSERT INTO bit_ranks (rank_name, rank_format, rank_flags) VALUES (?, ?, ?)', 'Upgrade banned', '{username}', 0);
    $db->Query('DELETE FROM bit_migrations WHERE version = 8');
    check(array_column(Migrator::Run($db), 'version') === [8], 'upgrade: link permission migration runs on an older database');
    $flags = $db->Query("SELECT rank_flags FROM bit_ranks WHERE rank_name LIKE 'Upgrade %' ORDER BY id")->FetchAll();
    check(array_map('intval', array_column($flags, 'rank_flags')) === [5 | App\Classes\Permissions::POSTING_LINKS, 0], 'upgrade: ranks with permissions may post links, empty ranks stay empty');

    // An installation from before two-factor authentication gets it, required by no rank.
    $db->Query('DROP TABLE bit_two_factor_codes');
    $db->Query('DROP TABLE bit_two_factor');
    $db->Query('ALTER TABLE bit_ranks DROP COLUMN rank_require_two_factor');
    $db->Query('DELETE FROM bit_migrations WHERE version = 9');
    check(array_column(Migrator::Run($db), 'version') === [9], 'upgrade: two-factor migration runs on an older database');
    check($db->TableExists('bit_two_factor') && $db->TableExists('bit_two_factor_codes'), 'upgrade: two-factor tables are added');
    check((int) $db->Query('SELECT COUNT(*) AS total FROM bit_ranks WHERE rank_require_two_factor <> 0')->FetchArray()['total'] === 0, 'upgrade: no rank requires two-factor authentication');

    // An installation from before custom logos keeps the images of its theme.
    $db->Query('ALTER TABLE bit_settings DROP COLUMN forum_logo');
    $db->Query('ALTER TABLE bit_settings DROP COLUMN forum_banner');
    $db->Query('DELETE FROM bit_migrations WHERE version = 10');
    check(array_column(Migrator::Run($db), 'version') === [10], 'upgrade: logo and banner migration runs on an older database');
    check($db->Query('SELECT forum_logo, forum_banner FROM bit_settings')->FetchArray() === ['forum_logo' => '', 'forum_banner' => ''], 'upgrade: no custom logo or banner is set');

    $db->Query('ALTER TABLE bit_settings DROP COLUMN forum_accent');
    $db->Query('DELETE FROM bit_migrations WHERE version = 11');
    check(array_column(Migrator::Run($db), 'version') === [11], 'upgrade: accent color migration runs on an older database');
    check($db->Query('SELECT forum_accent FROM bit_settings')->FetchArray() === ['forum_accent' => ''], 'upgrade: the colors of the theme stay in use');

    foreach (['forum_logo_mode', 'forum_banner_mode', 'forum_banner_color'] as $column)
        $db->Query('ALTER TABLE bit_settings DROP COLUMN ' . $column);
    $db->Query('DELETE FROM bit_migrations WHERE version = 12');
    check(array_column(Migrator::Run($db), 'version') === [12], 'upgrade: branding modes migration runs on an older database');
    check($db->Query('SELECT forum_logo_mode, forum_banner_mode, forum_banner_color FROM bit_settings')->FetchArray() === ['forum_logo_mode' => 'image', 'forum_banner_mode' => 'image', 'forum_banner_color' => ''], 'upgrade: the logo and banner stay visible');

    $db->Query('ALTER TABLE bit_settings DROP COLUMN forum_footer_logo');
    $db->Query('ALTER TABLE bit_settings DROP COLUMN forum_footer_logo_mode');
    $db->Query('DELETE FROM bit_migrations WHERE version = 13');
    check(array_column(Migrator::Run($db), 'version') === [13], 'upgrade: footer logo migration runs on an older database');
    check($db->Query('SELECT forum_footer_logo, forum_footer_logo_mode FROM bit_settings')->FetchArray() === ['forum_footer_logo' => '', 'forum_footer_logo_mode' => 'image'], 'upgrade: the footer logo of the theme stays in use');

    check($db->Close() === true, 'upgrade: connection closes cleanly');
}
catch (Throwable $e)
{
    check(false, 'upgrade: unexpected ' . get_class($e) . ': ' . $e->getMessage());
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

    $cleanup();
}

if ($failed > 0)
{
    fwrite(STDERR, $failed . ' test(s) failed.' . PHP_EOL);
    exit(1);
}

echo PHP_EOL . 'All migration upgrade tests passed.' . PHP_EOL;
exit(0);
