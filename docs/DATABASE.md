# Database Drivers Plan (MySQL + SQLite)

This plan covers adding SQLite support without breaking existing MySQL/MariaDB
installations. The project stays dependency-free: plain PHP, no Composer, no
query builder package, no external database abstraction library.

## Scope and decisions

- Supported drivers:
  - `mysql` - existing MySQL/MariaDB support.
  - `sqlite` - file-based SQLite database through `pdo_sqlite`.
- Only these two drivers are targeted. We do not build a generic cross-database
  query builder or a PostgreSQL abstraction ahead of time.
- Existing installs without a `driver` value in `app/config.php` keep using
  MySQL automatically.
- SQLite database files live under `app/storage/` (outside the public web
  root; `/app` is already blocked by web-server rules). The default installer
  path is `app/storage/bitboard.sqlite`.
- Work happens on feature branches and is merged to `main` only after the
  checklist for the current step passes.

## Architecture

Keep `App\Classes\Database` as the public facade so controllers, pages,
widgets, mods, and tools keep calling the same methods:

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

Inside the facade, delegate to a driver:

```text
app/Classes/Database.php                    facade
app/Classes/Database/DriverInterface.php    shared driver contract
app/Classes/Database/ResultInterface.php    shared query result contract
app/Classes/Database/MySqlDriver.php        MySQLi implementation
app/Classes/Database/MySqlResult.php        MySQLi result implementation
app/Classes/Database/SqliteDriver.php       SQLite PDO implementation
app/Classes/Database/SqliteResult.php       SQLite result implementation
app/Classes/Schema.php                      central MySQL/SQLite schema renderer
app/Classes/Install/ConfigWriter.php        installer app/config.php writer
app/migrations/022_convert_timestamps_to_utc.php  UTC upgrade migration
app/migrations/023_remove_implicit_timestamp_updates.php  explicit timestamp updates
```

The facade owns the single active result lifecycle:

- Starting a new `Query()` closes the previous result before preparing the new
  statement.
- Fetching/closing a result marks it closed; using that result again throws the
  same "No active query result" `DatabaseException` as before.
- `query_count` is tracked on the facade and increments only after a query
  executes successfully.
- `Database::FromConfig(array $config)` creates and selects the configured
  driver. Legacy `new Database($host, $user, $pass, $charset)` remains
  supported for MySQL during the transition.
- The facade exposes `Driver(): string` returning `mysql` or `sqlite`.
- Metadata helpers close any active facade result before inspecting the
  database.

## Common result and error interface

Both drivers implement the same contracts.

### Result contract - `ResultInterface`

Methods:

```php
public function FetchAll(?callable $callback = null): array;
public function FetchArray(): array;
public function NumRows(): int;
public function AffectedRows(): int;
public function Close(): void;
```

Rules:

- Same row-array semantics as the current MySQLi implementation.
- `FetchAll($callback)` preserves the existing callback/break behavior.
- `NumRows()` and `AffectedRows()` return the same values as today for MySQL.
- A result is single-use: after `FetchArray()`, `FetchAll()`, or `Close()`,
  further fetching on that result throws
  `DatabaseException('No active query result. Run Query() before fetching rows.')`.
- `Close()` is idempotent and must release native resources.
- `Query()` failures leave no stale active result behind.

### Error contract - `DatabaseException`

- Both drivers throw only `App\Classes\DatabaseException` (wrapping native
  MySQLi/PDO errors with message, integer code, and previous exception) for
  connection, database selection, prepare, execute, and driver setup failures.
- Native `mysqli_sql_exception`, `PDOException`, or driver warnings must not
  leak out to callers.
- A failed query resets result state so a later query can run normally.
- Transaction methods keep their boolean return behavior; no driver-specific
  transaction exception escapes.

## SQLite configuration and metadata helpers

`Database::FromConfig()` accepts SQLite with:

```php
$config['driver'] = 'sqlite';
$config['path'] = 'app/storage/bitboard.sqlite';
```

- Relative paths resolve from the project root; absolute paths are accepted.
- The configuration path must resolve inside `app/storage/` and the parent
  directory must already exist. `SqliteDriver` itself also accepts an absolute
  or project-relative path or `:memory:` for direct use and tests.
- The installer writes SQLite `path` values project-relative when possible so
  deployments stay movable. It creates a missing database file, rejects an
  existing non-empty file, and removes a newly created file if setup fails.
- Opening a file-backed connection enables `PRAGMA foreign_keys = ON`, a
  `PRAGMA busy_timeout` of 5000 ms (configurable on the driver constructor),
  and `PRAGMA journal_mode = WAL`.
- Metadata helpers are exposed on both the facade and `DriverInterface`:
  `TableExists($table)`, `ColumnExists($table, $column)`,
  `IndexExists($table, $index)`, and `ConstraintExists($table, $constraint)`.
  MySQL reads `information_schema`; SQLite reads `sqlite_master` and
  `pragma_table_info`, with named constraints detected from the stored
  `CREATE TABLE` SQL (`PRIMARY` is special-cased).

## Portable SQL helpers

- `Database::LockClause()` returns `' FOR UPDATE'` on MySQL and an empty
  string on SQLite, where writers are serialized without row-lock clauses.
- `Database::Upsert()` renders MySQL `ON DUPLICATE KEY UPDATE` and SQLite
  `ON CONFLICT (...) DO UPDATE` / `DO NOTHING` statements from one shared
  column/expression/parameter description.
- Shared queries use `LIMIT ? OFFSET ?`, omit auto-increment `id` columns on
  inserts, bind UTC cutoff timestamps instead of `NOW()`/`DATE_SUB(... INTERVAL)`,
  and use correlated subqueries instead of MySQL multi-table `UPDATE ... JOIN`.
- Login/registration throttles use metadata helpers instead of `SHOW TABLES`.
- Search uses MySQL `MATCH ... AGAINST` when FULLTEXT indexes exist on MySQL
  and falls back to `LIKE ... ESCAPE '!'` on SQLite or when FULLTEXT is
  unavailable.
- Migration `023_remove_implicit_timestamp_updates.php` removes legacy MySQL
  `ON UPDATE CURRENT_TIMESTAMP` attributes and drops old SQLite trigger
  emulation. Application edits update edited timestamps explicitly in UTC; other
  row updates no longer rewrite edited timestamps.

## Installer, CLI tools, and bundled mods

- Installer Step 2 reports both MySQLi and PDO SQLite requirements and requires
  PHP 8.0 plus at least one database extension. Step 3 renders a driver selector
  with MySQL connection fields or a SQLite file path, validates the selected
  extension and path on the server, and continues to use
  `Database::FromConfig()` in steps 4 and 5.
- `app/Classes/Install/ConfigWriter.php` writes `app/config.php`: MySQL keeps
  the legacy keys without a `driver` value, while SQLite writes
  `driver = 'sqlite'` and a validated project-relative or absolute `path`.
- `tools/bitboard.php` uses `Database::ConfiguredDriver()`/`SqlitePath()` and
  the `Database` facade. `health` checks the configured connection, core tables
  via `Schema::TableNames()`, required columns, and SQLite foreign-key/WAL
  settings. MySQL backup/restore keeps SQL dumps; SQLite backup uses
  `VACUUM INTO` snapshots and restore validates the header and
  `PRAGMA integrity_check`, refuses non-empty targets unless `--force`, and
  removes stale `-wal`/`-shm`/`-journal` sidecars.
- `Schema` also defines the chat mod tables (`bit_mod_chat_messages` and
  `bit_mod_chat_typing`) without adding them to the core schema list. Chat
  migrations 1 and 2 create them through `Schema::CreateTable()`, and migration 3
  removes the legacy MySQL implicit `ON UPDATE CURRENT_TIMESTAMP` attribute from
  `bit_mod_chat_typing.updated_at` on existing installs. Chat queries use
  `Database::Upsert()` and UTC storage helpers; social-login uses the shared
  provider/account tables and is verified on both drivers.

## UTC timestamp handling

UTC storage is enforced for both drivers:

- All stored timestamps are UTC.
- `Timezone` always uses `UTC` as its storage timezone and converts stored
  values to the configured site/member display timezone. Helpers used for
  writes and comparisons: `Timezone::StorageNow()`, `StorageTimestamp()`,
  `StorageDateTime()`, and `ToStorage()`. Display formatting continues through
  `Timezone::DateTime()`, `RelativeTime`, feeds, and sitemaps.
- MySQL driver pins every connection session with
  `SET time_zone = '+00:00'`. PHP-generated timestamps for database writes use
  the UTC storage helpers.
- SQLite stores timestamps as `TEXT` values in the documented `Y-m-d H:i:s`
  UTC format. Defaults use SQLite `CURRENT_TIMESTAMP` (UTC), and no SQLite
  localtime functions are used.
- Core timestamp columns were audited: the schema uses MySQL `TIMESTAMP`
  columns (no `DATETIME` columns). `TIMESTAMP` values are stored internally in
  UTC by MySQL, so pinning the session to UTC reads them correctly without
  rewriting existing data.
- Upgrade migration `022_convert_timestamps_to_utc.php`:
  - On MySQL, skips `TIMESTAMP` columns (already UTC internally) and converts
    any legacy `DATETIME` values from the pre-upgrade PHP storage timezone to
    UTC using DST-aware PHP conversion. Converted columns are normalized to
    their current `TIMESTAMP` definition so reruns are idempotent.
  - On SQLite it is a no-op because the baseline schema already stores UTC.
  - Existing installations should take a normal database backup before running
    migrations. The migration test fixture verifies winter/summer offsets,
    untouched `TIMESTAMP` data, and rerun idempotency.
- Timestamp conversion/display tests live in `tests/timezone.php` (offsets,
  DST transitions, PHP-default independence, MySQL session UTC) and
  `tests/database_schema.php` (legacy MySQL fixture).

## Handling all `CreateTable()` methods

The codebase has 21 table-creation methods across controllers/classes plus
installer inline DDL and `Migrator::CreateTable()`:

- `AccountController::CreateTable()`
- `AttachmentController::CreateTable()`
- `AuditController::CreateTable()`
- `BanController::CreateTable()`
- `CategoryController::CreateTable()`
- `ForumController::CreateTable()`
- `ForumSubscriptionController::CreateTable()`
- `MailController::CreateTable()`
- `NotificationController::CreateTable()`
- `PostController::CreateTable()`
- `PrefixController::CreateTable()`
- `RankController::CreateTable()`
- `RegistrationController::CreateTable()`
- `ReportController::CreateTable()`
- `SubForumController::CreateTable()`
- `SubscriptionController::CreateTable()`
- `ThreadController::CreateTable()`
- `ThreadReadController::CreateTable()`
- `LoginProviders::CreateTable()`
- `LoginThrottle::CreateTable()`
- `Migrator::CreateTable()` (internal migration table)

Implemented in `app/Classes/Schema.php`:

- All 21 `CreateTable()` methods keep their public names/signatures and
  delegate to `Schema::CreateTable()`; the installer `bit_settings` schema and
  `Migrator`'s `bit_migrations` table use the same central renderer.
- The schema class renders complete current logical definitions for MySQL and
  SQLite: columns/defaults, primary keys, unique/regular/fulltext indexes,
  named foreign keys, and checks.
- Fresh installs create the complete current core schema (26 tables including
  `bit_settings` and `bit_migrations`) on both drivers. MySQL keeps applying
  its numbered upgrades after table creation; those migrations remain
  idempotent on the complete fresh schema.
- `tests/database_schema.php` verifies every `CreateTable()` method on both
  drivers, fresh MySQL migrations, fresh SQLite baselines, SQLite foreign key
  cascades and explicit timestamp updates, and the MySQL UTC conversion fixture.
- The bundled chat mod tables are registered in `Schema::Tables()` for its
  migrations, but remain outside `Schema::TableNames()` and the core baseline so
  they are only created when the mod is enabled.

## Future migration rule

- Existing MySQL migrations `001`-`021` are frozen historical MySQL
  migrations; do not rewrite their behavior for SQLite.
- `Migrator::SQLITE_BASELINE_VERSION` is `21`. A fresh SQLite database runs
  `Schema::CreateCurrentSchema()` and records versions 1-21 in
  `bit_migrations` without replaying their callbacks. Migrations numbered 22
  and higher run on both drivers.
- On SQLite, the migration lock uses a `BEGIN IMMEDIATE` transaction that is
  committed on success and rolled back on failure; MySQL keeps
  `GET_LOCK`/`RELEASE_LOCK`. Migration recording uses a driver-specific
  upsert and UTC `applied_at` values.
- Every new migration added after the baseline must:
  1. Be idempotent and safe to retry.
  2. Support both `mysql` and `sqlite` explicitly, either by branching on
     `$db->Driver()` or by using shared driver helpers.
  3. Avoid unguarded MySQL-only DDL/DML (`AUTO_INCREMENT`, `AFTER`,
     `MODIFY`, `FULLTEXT`, `ON DUPLICATE KEY`, `NOW() - INTERVAL`, etc.).
  4. Work on both a fresh install and an upgrade from the previous version.
  5. Keep recording versions only after the callback succeeds.
- Migrations are tested on both drivers and should have a documented rollback
  or backup expectation for destructive changes.

## Step plan

1. **Step 1 - Driver facade and MySQL driver extraction** *(completed)*
   - Add `DriverInterface`, `ResultInterface`, `MySqlDriver`,
     `MySqlResult`.
   - Turn `Database` into the facade; keep its public API and MySQL behavior
     unchanged.
   - Add `Database::FromConfig()` with default `mysql` when `driver` is
     absent; reject unsupported drivers with `DatabaseException`.
   - Update application/API bootstrap (and safe installer steps) to use the
     factory.
   - Add MySQL driver regression tests (`php tests/database_driver.php`) and
     this plan document.

2. **Step 2 - SQLite PDO driver and result/error parity** *(completed)*
   - Implement `SqliteDriver` / `SqliteResult` with PDO SQLite and
     `PRAGMA foreign_keys = ON`, `journal_mode = WAL`, and a configurable
     `busy_timeout` (5000 ms default).
   - Add SQLite `Database::FromConfig()` support using a `path` under
     `app/storage/`, and parity for the facade result/error contract.
   - Add `TableExists()`, `ColumnExists()`, `IndexExists()`, and
     `ConstraintExists()` on the facade and both drivers.
   - Extend `tests/database_driver.php` to run shared contract checks on MySQL
     and SQLite, plus metadata, WAL concurrency, and busy-timeout tests.

3. **Step 3 - Driver-aware schema, `CreateTable()`, and UTC timestamps** *(completed on this branch)*
   - Add `app/Classes/Schema.php` and route every `CreateTable()`, installer
     `bit_settings`, and `bit_migrations` schema through it with complete
     logical MySQL/SQLite definitions.
   - Add SQLite baseline handling (versions 1-21 recorded via
     `Schema::CreateCurrentSchema()`), SQLite transaction-based migration lock,
     and driver-aware migration metadata/upsert helpers.
   - Pin MySQL sessions to UTC, make `Timezone` storage always UTC, update
     application timestamp writes/comparisons to UTC helpers, and add
     idempotent migration `022_convert_timestamps_to_utc.php` for legacy
     `DATETIME` data plus `TIMESTAMP` audit documentation.
   - Add `tests/timezone.php` and `tests/database_schema.php`; stop after
     Step 3 (portable shared SQL and endpoint verification remain Step 4).

4. **Step 4 - Portable SQL pass and full endpoint verification** *(completed on this branch)*
   - Add `Database::LockClause()` and `Database::Upsert()`, normalize
     `LIMIT ? OFFSET ?`, replace MySQL-only `NOW()`/`DATE_SUB(... INTERVAL)` and
     `SHOW TABLES` usage in core paths, omit auto-increment ids on inserts, and
     replace multi-table `UPDATE ... JOIN` with correlated subqueries.
   - Search keeps MySQL FULLTEXT when available and uses portable
     `LIKE ... ESCAPE '!'` on SQLite; thread/post edits write UTC timestamps
     explicitly.
   - Add migration `023_remove_implicit_timestamp_updates.php` and
     `tests/portable_flows.php`; verify real HTTP flows on isolated MySQL and
     SQLite sites (home, login/logout, registration/activation, search, thread
     reply, admin pages, settings API, feed, sitemap) with no PHP errors.

5. **Step 5 - Installer, tools, bundled mods, and docs** *(completed on this branch)*
   - Installer Step 2 reports MySQLi and PDO SQLite, Step 3 adds the driver
     selector with server-side validation, and `ConfigWriter` writes
     driver-specific `app/config.php` files. Steps 4 and 5 use
     `Database::FromConfig()`.
   - `tools/bitboard.php` has driver-aware `health`, MySQL SQL-dump
     backup/restore, and SQLite snapshot backup/restore with integrity and
     non-empty-target/`--force` protections.
   - Bundled chat tables live in `Schema`; chat migrations 1/2 use
     `Schema::CreateTable()`, migration 3 removes legacy MySQL implicit
     `ON UPDATE` behavior, and chat SQL uses portable upserts and UTC bindings.
     Social-login is verified on both drivers.
   - README, TODO, and docs/MODS match the shipped driver behavior. Verified with
     `php -l`, all test scripts (including `tests/install_config.php`), fresh
     HTTP installer flows on isolated MySQL and SQLite sites, driver-aware tools
     health/backup/restore, bundled mod enable/boot/migrate and endpoints, local
     `tools/bitboard.php health`/`mods`, local HTTP smoke, and `git diff --check`.

## Test checklist after each step

### Common checklist for every step

- [ ] `php -l` passes on every changed/new PHP file.
- [ ] `php tests/mods_api.php` passes.
- [ ] Relevant new/extended test script passes.
- [ ] `php tools/bitboard.php health` passes on the local MySQL install.
- [ ] `php tools/bitboard.php mods` reports no unexpected failure.
- [ ] `http://localhost/` returns HTTP 200 and a key page (thread/forum/admin
      where applicable) renders without errors.
- [ ] `git diff --check` is clean and the working tree is committed on the
      feature branch.
- [ ] No destructive database/data changes without a backup and verification.

### Step 1 specific checklist

- [ ] `Database::FromConfig()` works with existing config (no `driver` key)
      and explicit `driver = mysql`.
- [ ] Unsupported driver and missing MySQL config values throw
      `DatabaseException`.
- [ ] Legacy `new Database(host, user, pass)` + `SelectDatabase()` still works.
- [ ] Query binding works with both variadic parameters and array parameters.
- [ ] `FetchArray()`, `FetchAll()`, callback break behavior, `NumRows()`,
      `AffectedRows()`, and `LastInsertID()` match prior behavior.
- [ ] Transactions commit and roll back correctly.
- [ ] `query_count` increments per successful query.
- [ ] Closed-result reuse and query errors throw `DatabaseException` with the
      expected messages; a later query still works after an error.
- [ ] Existing MySQL site/API behavior is unchanged (no SQL semantics changed
      in this step).

### Step 2 specific checklist

- [ ] SQLite connection creates/opens a file under `app/storage/` with
      foreign keys, WAL, and busy timeout enabled.
- [ ] Same result/error API tests pass on MySQL and SQLite.
- [ ] Table/column/index/constraint metadata helpers pass on both drivers.
- [ ] Concurrent-ish read/write smoke test and transaction rollback work.
- [ ] Failed SQL resets state and does not leak PDO exceptions.

### Step 3 specific checklist

- [ ] Every `CreateTable()` method and installer schema path creates the full
      current schema on both drivers.
- [ ] SQLite fresh install records the baseline migration version; old MySQL
      migrations are not replayed on SQLite.
- [ ] A new test migration runs once on both drivers and is skipped on rerun.
- [ ] UTC storage and display conversion tests pass around non-UTC offsets/DST.
- [ ] Existing MySQL data conversion migration tested on a backup/fixture;
      timestamps verified before/after.
- [ ] Foreign keys/cascade behavior verified on SQLite.

### Step 4 specific checklist

- [ ] All core public/API/admin flows pass on both MySQL and SQLite:
      install/seed, register/login/logout, thread/post/reply/edit/delete,
      reactions, notifications, search, reports, moderation, settings,
      attachments metadata, themes, mods API.
- [ ] Search works on SQLite via fallback (or FTS5 if added) and still uses
      FULLTEXT on MySQL where supported.
- [ ] No `LIMIT ?, ?`, `FOR UPDATE`, `ON DUPLICATE KEY`, `NOW() - INTERVAL`,
      or unguarded MySQL DDL remains in shared code paths.
- [ ] Query-count and pagination checks pass on both drivers.

### Step 5 specific checklist

- [ ] Installer can complete a fresh MySQL install and a fresh SQLite install
      with driver-specific fields/config writing.
- [ ] SQLite file path validation/writability and existing-file handling are
      safe; config default remains MySQL-compatible.
- [ ] `health`, `backup`, and `restore` work for both drivers.
- [ ] Bundled chat and social-login mods install/enable/migrate on both drivers.
- [ ] README/docs/TODO match shipped behavior; final branch review complete
      before merge to `main`.
