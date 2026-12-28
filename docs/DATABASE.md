# Database Reference

BitBoard supports MySQL/MariaDB and SQLite through one dependency-free
`Database` facade. The project does not use Composer, a query builder, or an
external database abstraction package.

## Architecture

```text
app/Classes/Database.php                     public facade
app/Classes/Database/DriverInterface.php     driver contract
app/Classes/Database/ResultInterface.php     query result contract
app/Classes/Database/MySqlDriver.php         MySQLi implementation
app/Classes/Database/MySqlResult.php         MySQLi result implementation
app/Classes/Database/SqliteDriver.php        PDO SQLite implementation
app/Classes/Database/SqliteResult.php        SQLite result implementation
app/Classes/Schema.php                       shared MySQL/SQLite schema definitions
app/Classes/Migrator.php                     numbered migration runner
app/Classes/Install/ConfigWriter.php         installer config writer
app/migrations/001_initial_schema.php        baseline schema migration
app/migrations/002_password_reset_attempts.php  password reset throttle table
app/migrations/003_flood_control.php         flood control settings and table
app/migrations/004_smtp_transport.php        SMTP settings
app/migrations/005_registration_email_activation.php  email activation setting
app/migrations/006_address_bans.php           IP and email ban table
app/migrations/007_post_approval.php          first-post approval queue
app/migrations/008_link_permission.php        link posting permission for existing ranks
app/migrations/009_two_factor.php             two-factor authentication
```

Controllers, pages, widgets, mods, and tools keep calling the same facade:

```php
$db->Query(...)
$db->FetchArray()
$db->FetchAll()
$db->NumRows()
$db->AffectedRows()
$db->LastInsertID()
$db->BeginTransaction()
$db->Commit()
$db->RollBack()
$db->Close()
$db->TableExists(...)
$db->ColumnExists(...)
$db->IndexExists(...)
$db->ConstraintExists(...)
$db->LockClause()
$db->Upsert(...)
```

The facade keeps one active result at a time: starting a new `Query()` closes
the previous result, fetching or `Close()` closes the result, and using a
closed result throws `DatabaseException('No active query result. Run Query()
before fetching rows.')`. `Database::$query_count` increments only after a
successful query execution.

`Database::Driver()` returns `mysql` or `sqlite`. `Database::FromConfig()` is
the normal connection factory; a missing or empty `driver` key defaults to
`mysql`. The legacy `new Database($host, $user, $pass, $charset)` constructor
remains available for MySQL.

## Configuration

MySQL/MariaDB:

```php
$config['host'] = 'localhost';
$config['user'] = 'bitboard';
$config['pass'] = 'change-me';
$config['name'] = 'bitboard';
```

SQLite:

```php
$config['driver'] = 'sqlite';
$config['path'] = 'app/storage/bitboard.sqlite';
```

- `Database::ConfiguredDriver($config)` resolves and validates the driver name.
- `Database::SqlitePath($config)` resolves relative SQLite paths from the
  project root and accepts absolute paths only when the final file resolves
  inside `app/storage/`.
- The parent directory must already exist. The installer creates missing
  SQLite files, rejects existing non-empty files, and deletes newly created
  files if setup fails.
- `ConfigWriter` stores SQLite paths project-relative when possible; MySQL
  configs omit a `driver` key for backwards compatibility.
- SQLite connections enable `PRAGMA foreign_keys = ON`, `journal_mode = WAL`,
  and a configurable `busy_timeout` (5000 ms by default).
- MySQL connections use UTF-8 (`utf8`/`utf8mb4` as configured by the caller)
  and pin each session to UTC with `SET time_zone = '+00:00'`.

## Result and error contracts

Both drivers return `ResultInterface` results with the same row-array
semantics as MySQLi:

- `FetchArray()` returns the last/last-remaining row array, or `[]` when empty.
- `FetchAll()` returns all rows; an optional callback can early-break by
  returning `'break'`.
- `NumRows()` reports buffered rows; `AffectedRows()` reports affected rows.
- `Close()` is idempotent and releases native resources.
- Native MySQLi errors and PDO exceptions are wrapped in
  `App\Classes\DatabaseException`, preserving the driver error code and
  previous exception. Failed queries leave no stale active result.

## Portable SQL helpers

- `Database::LockClause()` returns `' FOR UPDATE'` on MySQL and `''` on SQLite.
- `Database::Upsert()` renders MySQL `ON DUPLICATE KEY UPDATE` and SQLite
  `ON CONFLICT (...) DO UPDATE` / `DO NOTHING`.
- Shared queries use `LIMIT ? OFFSET ?`, omit auto-increment ids on inserts,
  bind UTC timestamps instead of `NOW()` / `INTERVAL`, and use correlated
  subqueries instead of MySQL multi-table `UPDATE ... JOIN`.
- Search keeps MySQL `FULLTEXT` when available and uses a portable
  `LIKE ... ESCAPE '!'` fallback on SQLite or when FULLTEXT is unavailable.
- Metadata helpers use `information_schema` on MySQL and `sqlite_master` /
  `pragma_table_info` on SQLite.

## Schema

`app/Classes/Schema.php` is the single source of table definitions for all 31
core tables, including `bit_settings` and `bit_migrations`. Every
`CreateTable()` method delegates to `Schema::CreateTable()`.

- Logical definitions cover columns, defaults, primary keys, indexes,
  foreign keys, and checks for both drivers.
- MySQL renders `CREATE TABLE IF NOT EXISTS ... ENGINE=InnoDB`; SQLite renders
  equivalent `CREATE TABLE IF NOT EXISTS` statements and indexes.
- Core timestamp columns use `TIMESTAMP` on MySQL (stored internally in UTC)
  and `TEXT` UTC values in `Y-m-d H:i:s` format on SQLite. No `DATETIME`
  columns or SQLite localtime functions are used.
- The bundled chat mod tables (`bit_mod_chat_messages` and
  `bit_mod_chat_typing`) are defined in `Schema` for mod migrations, but are
  not part of the core table list or baseline.

## Migrations

`app/migrations/001_initial_schema.php` is the squashed baseline. It calls
`Schema::CreateCurrentSchema()` idempotently and is recorded as version `1` in
`bit_migrations` on fresh installs. `002_password_reset_attempts.php` adds the
forgot-password throttle table for existing installs. `003_flood_control.php`
adds the flood control settings and the `bit_flood_control` table.
`004_smtp_transport.php` adds the SMTP settings.
`005_registration_email_activation.php` adds the email activation setting.
`006_address_bans.php` adds the `bit_address_bans` table.
`007_post_approval.php` adds the `bit_pending_posts` table, the approval count of
ranks, and the link between a held post and its attachments.
`008_link_permission.php` grants the link posting permission to existing ranks that
have any permission, so nothing changes until an administrator removes it.
`009_two_factor.php` adds the `bit_two_factor` and `bit_two_factor_codes` tables and
the rank setting that requires two-factor authentication.
`010_forum_branding.php` adds the uploaded logo and banner to the forum settings.
`011_accent_color.php` adds the accent color to the forum settings.
`012_branding_modes.php` adds the choice between an image, a color, and nothing for the
logo and banner.
`013_footer_logo.php` adds the uploaded footer logo.

- Future migrations continue sequentially from `014`.
- Each migration file returns `version`, `name`, and an `up` callable; versions
  must match filenames and stay sequential.
- Migrations run on both drivers in order and are recorded only after the
  callback succeeds.
- SQLite migration locking uses `BEGIN IMMEDIATE` with commit/rollback; MySQL
  uses `GET_LOCK` / `RELEASE_LOCK`.
- `Migrator::Status($db)` lists applied and pending versions.
- Development databases created before the pre-release squash should be
  reset/reinstalled instead of upgraded across the reset numbering.

Every new migration must:

1. Be idempotent and safe to retry.
2. Support both `mysql` and `sqlite` explicitly or use shared helpers.
3. Avoid unguarded MySQL-only DDL/DML (`AUTO_INCREMENT`, `AFTER`, `MODIFY`,
   `FULLTEXT`, `ON DUPLICATE KEY`, `NOW() - INTERVAL`, etc.).
4. Work on both fresh installs and upgrades.
5. Have a documented backup/rollback expectation for destructive changes.

## UTC timestamps

All stored timestamps are UTC. `Timezone` uses UTC for storage and converts
values for display in the site or member timezone.

Helpers: `Timezone::StorageNow()`, `StorageTimestamp()`, `StorageDateTime()`,
`ToStorage()`, `DateTime()`, `RelativeTime`, feeds, and sitemaps.

## Installer, CLI tools, and bundled mods

- Installer steps 2 and 3 report and validate MySQLi/PDO SQLite requirements
  and driver-specific connection fields or SQLite path.
- Installer steps 4 and 5 use `Database::FromConfig()`.
- `tools/bitboard.php` supports `health`, `mods`, `backup`, and `restore` for
  both drivers. MySQL backups are SQL dumps; SQLite backups use `VACUUM INTO`
  snapshots. Restore verifies headers/integrity, protects non-empty databases
  unless `--force`, and removes stale SQLite sidecars.
- Bundled chat migrations create their tables through `Schema::CreateTable()`;
  chat migration 3 removes legacy MySQL implicit `ON UPDATE CURRENT_TIMESTAMP`
  behavior on existing installs. Chat queries use `Database::Upsert()` and UTC
  storage helpers. Social login uses the shared account/provider tables.

## Tests

```bash
php tests/database_driver.php
php tests/database_schema.php
php tests/timezone.php
php tests/portable_flows.php
php tests/install_config.php
php tests/migration_upgrade.php
php tests/installer_flow.php all examples
```

CI (`.github/workflows/ci.yml`) runs PHP 8.0-8.4 with MySQL, MariaDB, and
SQLite on Ubuntu, plus a Windows SQLite installer-flow job.