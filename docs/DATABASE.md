# Database Drivers Plan (MySQL + SQLite)

This plan covers adding SQLite support without breaking existing MySQL/MariaDB
installations. The project stays dependency-free: plain PHP, no Composer, no
query builder package, no external database abstraction library.

## Scope and decisions

- Supported drivers:
  - `mysql` — existing MySQL/MariaDB support.
  - `sqlite` — file-based SQLite database through `pdo_sqlite`.
- Only these two drivers are targeted. We do not build a generic cross-database
  query builder or a PostgreSQL abstraction ahead of time.
- Existing installs without a `driver` value in `app/config.php` keep using
  MySQL automatically.
- SQLite database files live under `app/storage/` (outside the public web
  root; `/app` is already blocked by web-server rules). The default planned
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

## Common result and error interface

Both drivers implement the same contracts.

### Result contract — `ResultInterface`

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

### Error contract — `DatabaseException`

- Both drivers throw only `App\Classes\DatabaseException` (wrapping native
  MySQLi/PDO errors with message, integer code, and previous exception) for
  connection, database selection, prepare, execute, and driver setup failures.
- Native `mysqli_sql_exception`, `PDOException`, or driver warnings must not
  leak out to callers.
- A failed query resets result state so a later query can run normally.
- Transaction methods keep their boolean return behavior; no driver-specific
  transaction exception escapes.

## SQLite configuration and metadata helpers

\`Database::FromConfig()\` accepts SQLite with:

\`\`\`php
$config['driver'] = 'sqlite';
$config['path'] = 'app/storage/bitboard.sqlite';
\`\`\`

- Relative paths resolve from the project root; absolute paths are accepted.
- The configuration path must resolve inside \`app/storage/\` and the parent
  directory must already exist. \`SqliteDriver\` itself also accepts an absolute
  or project-relative path or \`:memory:\` for direct use and tests.
- Opening a file-backed connection enables \`PRAGMA foreign_keys = ON\`, a
  \`PRAGMA busy_timeout\` of 5000 ms (configurable on the driver constructor),
  and \`PRAGMA journal_mode = WAL\`.
- Metadata helpers are exposed on both the facade and \`DriverInterface\`:
  \`TableExists($table)\`, \`ColumnExists($table, $column)\`,
  \`IndexExists($table, $index)\`, and \`ConstraintExists($table, $constraint)\`.
  MySQL reads \`information_schema\`; SQLite reads \`sqlite_master\` and
  \`pragma_table_info\`, with named constraints detected from the stored
  \`CREATE TABLE\` SQL (\`PRIMARY\` is special-cased).

## UTC timestamp handling

Target policy for both drivers:

- All stored timestamps are UTC.
- PHP formats and converts timestamps for display through `Timezone`, with
  storage interpreted as UTC and display in the configured site/member
  timezone.
- New SQL must not depend on the database server's local timezone:
  - Use UTC timestamps generated in PHP and passed as bound parameters, or
    `CURRENT_TIMESTAMP` only when the connection/session is explicitly pinned
    to UTC.
  - Replace MySQL-only expressions such as `NOW() - INTERVAL ...` with PHP
    cutoff timestamps.
  - Replace `ON UPDATE CURRENT_TIMESTAMP` behavior with explicit timestamp
    updates in PHP/SQL.
  - Avoid mixing driver/server local time with `DateTimeImmutable` values.
- MySQL driver: pin the session timezone to UTC on every connection
  (`time_zone = '+00:00'`) and set PHP's storage timezone to UTC.
- SQLite driver: store UTC values in a single documented text format
  (ISO-8601 / `Y-m-d H:i:s` consistent with existing columns) and never rely
  on SQLite localtime functions.
- Existing MySQL data:
  - Audit every timestamp column (`TIMESTAMP` vs `DATETIME`) before changing
    connection/session timezone behavior.
  - MySQL `TIMESTAMP` columns are stored internally in UTC but read/written
    through the connection timezone; existing `DATETIME` or app-written local
    values may need an explicit conversion.
  - Ship an upgrade migration (or documented one-time conversion) that
    converts existing pre-UTC MySQL data to UTC, with a database backup and
    verification before/after. Do not silently shift existing timestamps.
  - Test around timezone offsets and DST transitions, plus existing installed
    data fixtures.
- Steps 1 and 2 do not change timestamp behavior yet; they only establish the
  contracts and drivers. Timestamp conversion is implemented in a later step
  with its own migration/tests.

## Handling all `CreateTable()` methods

The codebase currently has 21 table-creation methods across controllers/classes
plus installer inline DDL and `Migrator::CreateTable()`:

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

Plan:

- Do not leave MySQL DDL inside these methods as the only schema path.
- Route each existing `CreateTable()` through a driver-aware schema layer
  (central logical table definitions rendered for MySQL and SQLite, or explicit
  driver branches) while keeping the existing public method names/signatures
  so installer, migrations, and mods continue to call them.
- Fresh SQLite installs create the complete current schema (all core tables +
  provider/login tables + migration table). MySQL keeps its current creation
  path and migrations.
- Add a test asserting every `CreateTable()` method works on both drivers.
- Step 1 leaves existing `CreateTable()` methods unchanged; this is a later
  step in the plan.

## Future migration rule

- Existing MySQL migrations `001`–`021` are frozen historical MySQL
  migrations; do not rewrite their behavior for SQLite.
- Fresh SQLite installs establish the current schema as a baseline and record
  the current migration version in `bit_migrations` so old MySQL-only
  migrations are not replayed on SQLite.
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

1. **Step 1 — Driver facade and MySQL driver extraction** *(completed)*
   - Add `DriverInterface`, `ResultInterface`, `MySqlDriver`,
     `MySqlResult`.
   - Turn `Database` into the facade; keep its public API and MySQL behavior
     unchanged.
   - Add `Database::FromConfig()` with default `mysql` when `driver` is
     absent; reject unsupported drivers with `DatabaseException`.
   - Update application/API bootstrap (and safe installer steps) to use the
     factory.
   - Add MySQL driver regression tests (`php tests/database_driver.php`) and this plan document.
   - Stop after Step 1; SQLite driver is not added yet.

2. **Step 2 — SQLite PDO driver and result/error parity** *(completed on this branch)*
   - Implement \`SqliteDriver\` / \`SqliteResult\` with PDO SQLite and
     \`PRAGMA foreign_keys = ON\`, \`journal_mode = WAL\`, and a configurable
     \`busy_timeout\` (5000 ms default).
   - Add SQLite \`Database::FromConfig()\` support using a \`path\` under
     \`app/storage/\`, and parity for the facade result/error contract.
   - Add \`TableExists()\`, \`ColumnExists()\`, \`IndexExists()\`, and
     \`ConstraintExists()\` on the facade and both drivers.
   - Extend \`tests/database_driver.php\` to run shared contract checks on MySQL
     and SQLite, plus metadata, WAL concurrency, and busy-timeout tests.
   - Stop after Step 2; schema/\`CreateTable()\` and UTC timestamp changes are
     not part of this step.

3. **Step 3 — Driver-aware schema, `CreateTable()`, and UTC timestamps**
   - Centralize/render all 21 `CreateTable()` schemas plus migration table and
     SQLite baseline schema.
   - Add SQLite baseline migration handling and future migration rules.
   - Implement UTC storage policy and existing MySQL data conversion migration.

4. **Step 4 — Portable SQL pass and full endpoint verification**
   - Normalize `LIMIT ? OFFSET ?`, upsert helper, lock clause, timestamp
     updates, `LIKE` search fallback, and MySQL-only interval expressions.
   - Verify forum/auth/admin flows on both drivers.

5. **Step 5 — Installer, tools, bundled mods, and docs**
   - Installer driver selector (MySQL fields vs SQLite file path), config
     writing, schema setup, and step 4/5 factories.
   - Driver-aware health check, backup, and restore.
   - Port bundled chat/social-login SQL/migrations.
   - Update README/docs/TODO and complete final verification matrix.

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
