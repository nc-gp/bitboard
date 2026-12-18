<?php

declare(strict_types=1);

use App\Classes\Database;
use App\Classes\Database\MySqlDriver;
use App\Classes\Database\ResultInterface;
use App\Classes\Database\SqliteDriver;
use App\Classes\DatabaseException;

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

function expectDatabaseException(callable $callback, string $message, ?string $expectedMessage = null): ?DatabaseException
{
    try
    {
        $callback();
        check(false, $message);
        return null;
    }
    catch (DatabaseException $e)
    {
        if ($expectedMessage !== null)
        {
            check($e->getMessage() === $expectedMessage, $message . ' (message: ' . $e->getMessage() . ')');
            return $e;
        }

        check(true, $message);
        return $e;
    }
    catch (Throwable $e)
    {
        check(false, $message . ' (got ' . get_class($e) . ': ' . $e->getMessage() . ')');
        return null;
    }
}

function runContractSuite(string $label, Database $db, string $table, string $createSql, string $dropSql): void
{
    $db->Query($createSql);

    $returned = $db->Query('SELECT ? AS a, ? AS b, ? AS c', 'alpha', 42, 'beta');
    check($returned === $db, $label . ': Query returns the facade');
    $row = $db->FetchArray();
    check($row['a'] === 'alpha' && (int) $row['b'] === 42 && $row['c'] === 'beta', $label . ': variadic parameters bind correctly');

    $row = $db->Query('SELECT ? AS a, ? AS b', ['array-one', 7])->FetchArray();
    check($row['a'] === 'array-one' && (int) $row['b'] === 7, $label . ': array parameters bind correctly');

    $row = $db->Query('SELECT ? AS a, ? AS b, ? AS c', 'mixed', [8, 'array-tail'])->FetchArray();
    check($row['a'] === 'mixed' && (int) $row['b'] === 8 && $row['c'] === 'array-tail', $label . ': mixed variadic/array parameters bind correctly');

    $db->Query('INSERT INTO ' . $table . ' (label, number) VALUES (?, ?)', 'one', 1);
    check((int) $db->LastInsertID() === 1, $label . ': LastInsertID returns inserted id');
    check($db->AffectedRows() === 1, $label . ': AffectedRows reports inserted row');

    $db->Query('INSERT INTO ' . $table . ' (label, number) VALUES (?, ?)', ['two', 2]);
    $db->Query('INSERT INTO ' . $table . ' (label, number) VALUES (?, ?)', 'three', 3);

    $db->Query('SELECT id FROM ' . $table);
    check($db->NumRows() === 3, $label . ': NumRows reports result rows');

    $row = $db->Query('SELECT label, number FROM ' . $table . ' WHERE label = ? LIMIT 1', 'two')->FetchArray();
    check(($row['label'] ?? null) === 'two' && (int) ($row['number'] ?? 0) === 2, $label . ': FetchArray returns expected row');

    $rows = $db->Query('SELECT label FROM ' . $table . ' ORDER BY id ASC')->FetchAll();
    check(count($rows) === 3 && $rows[0]['label'] === 'one' && $rows[1]['label'] === 'two' && $rows[2]['label'] === 'three', $label . ': FetchAll returns all rows in order');

    $seen = [];
    $callbackRows = $db->Query('SELECT label FROM ' . $table . ' ORDER BY id ASC')->FetchAll(static function (array $row) use (&$seen) {
        $seen[] = $row['label'];
        return count($seen) === 2 ? 'break' : null;
    });
    check($seen === ['one', 'two'], $label . ': FetchAll callback can break early');
    check($callbackRows === [], $label . ': FetchAll with callback returns empty result like before');

    $beforeCount = $db->query_count;
    $db->Query('SELECT 1 AS value')->FetchArray();
    check($db->query_count === $beforeCount + 1, $label . ': query_count increments per successful query');

    $beforeCount = $db->query_count;
    $missingTable = 'bb_missing_' . bin2hex(random_bytes(4));
    expectDatabaseException(
        static fn () => $db->Query('SELECT * FROM ' . $missingTable),
        $label . ': missing table query throws DatabaseException'
    );
    check($db->query_count === $beforeCount, $label . ': failed query does not increment query_count');
    expectDatabaseException(
        static fn () => $db->FetchArray(),
        $label . ': failed query leaves no active result',
        'No active query result. Run Query() before fetching rows.'
    );

    $prepareError = expectDatabaseException(
        static fn () => $db->Query('SELEC FROM'),
        $label . ': prepare error throws DatabaseException'
    );
    check($prepareError !== null && $prepareError->getPrevious() instanceof Throwable, $label . ': prepare error wraps previous exception');

    $beforeCount = $db->query_count;
    $executeError = expectDatabaseException(
        static fn () => $db->Query('INSERT INTO ' . $table . ' (id, label, number) VALUES (?, ?, ?)', 1, 'duplicate', 9),
        $label . ': execute error throws DatabaseException'
    );
    check($db->query_count === $beforeCount, $label . ': execute failure does not increment query_count');
    check($executeError !== null && $executeError->getPrevious() instanceof Throwable, $label . ': execute error wraps previous exception');
    check((int) $db->Query('SELECT 9 AS value')->FetchArray()['value'] === 9, $label . ': later query works after execute error');

    $db->Query('SELECT 1 AS value')->FetchArray();
    expectDatabaseException(
        static fn () => $db->FetchArray(),
        $label . ': FetchArray after closed result throws expected message',
        'No active query result. Run Query() before fetching rows.'
    );
    $db->Query('SELECT 1 AS value')->FetchAll();
    expectDatabaseException(
        static fn () => $db->FetchAll(),
        $label . ': FetchAll after closed result throws expected message',
        'No active query result. Run Query() before fetching rows.'
    );
    expectDatabaseException(
        static fn () => $db->AffectedRows(),
        $label . ': AffectedRows without active result throws expected message',
        'No active query result. Run Query() before fetching rows.'
    );

    $db->Query('SELECT label FROM ' . $table . ' ORDER BY id ASC');
    $rows = $db->Query('SELECT label FROM ' . $table . ' ORDER BY id ASC')->FetchAll();
    check(count($rows) === 3, $label . ': new Query closes previous result');

    $db->Query('DELETE FROM ' . $table);
    check($db->BeginTransaction() === true, $label . ': BeginTransaction returns true');
    $db->Query('INSERT INTO ' . $table . ' (label, number) VALUES (?, ?)', 'rollback', 100);
    check($db->RollBack() === true, $label . ': RollBack returns true');
    $count = (int) $db->Query('SELECT COUNT(*) AS total FROM ' . $table)->FetchArray()['total'];
    check($count === 0, $label . ': RollBack discards inserted row');

    check($db->BeginTransaction() === true, $label . ': second BeginTransaction returns true');
    $db->Query('INSERT INTO ' . $table . ' (label, number) VALUES (?, ?)', 'commit', 101);
    check($db->Commit() === true, $label . ': Commit returns true');
    $count = (int) $db->Query('SELECT COUNT(*) AS total FROM ' . $table)->FetchArray()['total'];
    check($count === 1, $label . ': Commit persists inserted row');

    $db->Query($dropSql);
}

function runMetadataAssertions(string $label, Database $db, string $table, string $indexName, string $uniqueConstraint, string $fkConstraint): void
{
    check($db->TableExists($table), $label . ': TableExists finds existing table');
    check(!$db->TableExists($table . '_missing'), $label . ': TableExists returns false for missing table');
    check($db->ColumnExists($table, 'label'), $label . ': ColumnExists finds existing column');
    check(!$db->ColumnExists($table, 'missing_column'), $label . ': ColumnExists returns false for missing column');
    check($db->IndexExists($table, $indexName), $label . ': IndexExists finds existing index');
    check(!$db->IndexExists($table, $indexName . '_missing'), $label . ': IndexExists returns false for missing index');
    check($db->ConstraintExists($table, $uniqueConstraint), $label . ': ConstraintExists finds unique constraint');
    check($db->ConstraintExists($table, $fkConstraint), $label . ': ConstraintExists finds foreign key constraint');
    check($db->ConstraintExists($table, 'PRIMARY'), $label . ': ConstraintExists finds primary key constraint');
    check(!$db->ConstraintExists($table, 'missing_constraint'), $label . ': ConstraintExists returns false for missing constraint');
}

function runSqliteTests(string $relativePath, string $fullPath, string $suffix): void
{
    check(!is_file($fullPath), 'sqlite: test database file does not exist before connection');

    $sqlite = Database::FromConfig(['driver' => 'sqlite', 'path' => $relativePath]);
    check($sqlite->Driver() === 'sqlite', 'sqlite: FromConfig creates sqlite facade');
    check(is_file($fullPath), 'sqlite: connection creates database file under app/storage');

    $fkRow = $sqlite->Query('PRAGMA foreign_keys')->FetchArray();
    check((int) array_values($fkRow)[0] === 1, 'sqlite: foreign key enforcement is enabled');

    $busyRow = $sqlite->Query('PRAGMA busy_timeout')->FetchArray();
    check((int) array_values($busyRow)[0] === 5000, 'sqlite: default busy timeout is enabled');

    $journalRow = $sqlite->Query('PRAGMA journal_mode')->FetchArray();
    check(strtolower((string) array_values($journalRow)[0]) === 'wal', 'sqlite: WAL journal mode is enabled');

    $row = $sqlite->Query('SELECT ? AS i, ? AS f, ? AS s, ? AS n, ? AS b', 7, 1.25, 'text', null, true)->FetchArray();
    check(
        (int) ($row['i'] ?? 0) === 7 && (PHP_VERSION_ID < 80100 || $row['i'] === 7),
        'sqlite: integer binding returns integer value'
    );
    check((float) $row['f'] === 1.25, 'sqlite: float binding returns float value');
    check($row['s'] === 'text', 'sqlite: string binding works');
    check(array_key_exists('n', $row) && $row['n'] === null, 'sqlite: null binding works');
    check((int) $row['b'] === 1, 'sqlite: boolean binding works');

    $metaTable = 'bb_meta_test_' . $suffix;
    $unique = 'uq_' . $suffix;
    $fk = 'fk_' . $suffix;
    $idx = 'idx_' . $suffix;

    try
    {
        $sqlite->Query(
            'CREATE TABLE ' . $metaTable . ' ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, '
            . 'parent_id INTEGER NULL, '
            . 'label TEXT NOT NULL, '
            . 'CONSTRAINT ' . $unique . ' UNIQUE (label), '
            . 'CONSTRAINT ' . $fk . ' FOREIGN KEY (parent_id) REFERENCES ' . $metaTable . ' (id)'
            . ')'
        );
        $sqlite->Query('CREATE INDEX ' . $idx . ' ON ' . $metaTable . ' (parent_id)');

        runMetadataAssertions('sqlite', $sqlite, $metaTable, $idx, $unique, $fk);

        $fkError = expectDatabaseException(
            static fn () => $sqlite->Query('INSERT INTO ' . $metaTable . ' (parent_id, label) VALUES (?, ?)', 999, 'bad'),
            'sqlite: foreign key enforcement rejects missing parent row'
        );
        check($fkError !== null && $fkError->getPrevious() instanceof PDOException, 'sqlite: foreign key failure wraps PDOException');
        check((int) $sqlite->Query('SELECT COUNT(*) AS total FROM ' . $metaTable)->FetchArray()['total'] === 0, 'sqlite: query works after foreign key failure');
    }
    finally
    {
        try
        {
            $sqlite->Query('DROP TABLE IF EXISTS ' . $metaTable);
        }
        catch (Throwable $ignored)
        {
        }
    }

    $contractTable = 'bb_driver_test_' . $suffix;
    runContractSuite(
        'sqlite',
        $sqlite,
        $contractTable,
        'CREATE TABLE ' . $contractTable . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, label TEXT NOT NULL, number INTEGER NOT NULL)',
        'DROP TABLE IF EXISTS ' . $contractTable
    );
    check($sqlite->Close() === true, 'sqlite: Close returns true');

    // Two connections to the same WAL database: reads stay available while a
    // writer has an open transaction, and committed changes become visible.
    $sqliteA = Database::FromConfig(['driver' => 'sqlite', 'path' => $fullPath]);
    $sqliteB = Database::FromConfig(['driver' => 'sqlite', 'path' => $relativePath]);
    $sqliteC = null;
    $concurrencyTable = 'bb_concurrency_test_' . $suffix;

    try
    {
        $sqliteA->Query('CREATE TABLE ' . $concurrencyTable . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, value TEXT NOT NULL)');
        $sqliteA->Query('INSERT INTO ' . $concurrencyTable . ' (value) VALUES (?)', 'first');

        $count = (int) $sqliteB->Query('SELECT COUNT(*) AS total FROM ' . $concurrencyTable)->FetchArray()['total'];
        check($count === 1, 'sqlite: second connection sees committed write');

        check($sqliteA->BeginTransaction() === true, 'sqlite: BeginTransaction returns true for concurrency test');
        $sqliteA->Query('INSERT INTO ' . $concurrencyTable . ' (value) VALUES (?)', 'uncommitted');
        $count = (int) $sqliteB->Query('SELECT COUNT(*) AS total FROM ' . $concurrencyTable)->FetchArray()['total'];
        check($count === 1, 'sqlite: WAL reader does not see uncommitted write from another connection');
        check($sqliteA->Commit() === true, 'sqlite: Commit returns true for concurrency test');
        $count = (int) $sqliteB->Query('SELECT COUNT(*) AS total FROM ' . $concurrencyTable)->FetchArray()['total'];
        check($count === 2, 'sqlite: committed write becomes visible to second connection');

        $sqliteA->Query('DELETE FROM ' . $concurrencyTable);
        check($sqliteA->BeginTransaction() === true, 'sqlite: BeginTransaction returns true for lock test');
        $sqliteA->Query('INSERT INTO ' . $concurrencyTable . ' (value) VALUES (?)', 'locked');

        $sqliteC = new Database(new SqliteDriver($fullPath, 100));
        $timeoutRow = $sqliteC->Query('PRAGMA busy_timeout')->FetchArray();
        check((int) array_values($timeoutRow)[0] === 100, 'sqlite: custom busy timeout is configured');

        $started = microtime(true);
        $lockedError = expectDatabaseException(
            static fn () => $sqliteC->Query('INSERT INTO ' . $concurrencyTable . ' (value) VALUES (?)', 'blocked'),
            'sqlite: write against locked database throws DatabaseException'
        );
        $elapsed = microtime(true) - $started;
        check($elapsed >= 0.05, 'sqlite: busy timeout waits before failing locked write');
        check($lockedError !== null && $lockedError->getPrevious() instanceof PDOException, 'sqlite: locked write wraps PDOException');

        check($sqliteA->RollBack() === true, 'sqlite: RollBack returns true after lock test');
        $count = (int) $sqliteB->Query('SELECT COUNT(*) AS total FROM ' . $concurrencyTable)->FetchArray()['total'];
        check($count === 0, 'sqlite: rollback discards write across connections');
    }
    finally
    {
        if ($sqliteC instanceof Database)
        {
            try
            {
                $sqliteC->Close();
            }
            catch (Throwable $ignored)
            {
            }
        }

        $sqliteA->Close();
        $sqliteB->Close();
    }
}

require dirname(__DIR__) . '/app/config.php';

check(isset($config) && is_array($config), 'app config is available');

$suffix = bin2hex(random_bytes(4));

// Factory defaults and validation.
$defaultConfig = $config;
unset($defaultConfig['driver']);
$db = Database::FromConfig($defaultConfig);
check($db->Driver() === 'mysql', 'FromConfig defaults to mysql when driver is absent');
check((int) $db->Query('SELECT 1 AS value')->FetchArray()['value'] === 1, 'FromConfig connection executes queries');
$db->Close();

$explicitConfig = $config;
$explicitConfig['driver'] = 'MySQL';
$db = Database::FromConfig($explicitConfig);
check($db->Driver() === 'mysql', 'FromConfig accepts explicit mysql driver');
$db->Close();

expectDatabaseException(
    static fn () => Database::FromConfig(['driver' => 'pgsql'] + $config),
    'unsupported driver throws DatabaseException'
);
expectDatabaseException(
    static fn () => Database::FromConfig(['driver' => ['mysql']] + $config),
    'non-string driver throws DatabaseException'
);

foreach (['host', 'user', 'pass', 'name'] as $key)
{
    $badConfig = $config;
    unset($badConfig[$key]);
    expectDatabaseException(
        static fn () => Database::FromConfig($badConfig),
        'missing config key "' . $key . '" throws DatabaseException'
    );
}

$badConfig = $config;
$badConfig['host'] = '';
expectDatabaseException(
    static fn () => Database::FromConfig($badConfig),
    'empty host throws DatabaseException'
);
$badConfig = $config;
$badConfig['name'] = '';
expectDatabaseException(
    static fn () => Database::FromConfig($badConfig),
    'empty database name throws DatabaseException'
);

expectDatabaseException(
    static fn () => Database::FromConfig(['driver' => 'sqlite']),
    'sqlite config missing path throws DatabaseException'
);
expectDatabaseException(
    static fn () => Database::FromConfig(['driver' => 'sqlite', 'path' => ['bad']]),
    'sqlite config invalid path throws DatabaseException'
);
expectDatabaseException(
    static fn () => Database::FromConfig(['driver' => 'sqlite', 'path' => ':memory:']),
    'sqlite config rejects in-memory database path'
);
expectDatabaseException(
    static fn () => Database::FromConfig(['driver' => 'sqlite', 'path' => 'app/config.php']),
    'sqlite config path outside app/storage throws DatabaseException'
);
$missingSqliteDir = 'app/storage/bb_missing_' . $suffix . '/test.sqlite';
expectDatabaseException(
    static fn () => Database::FromConfig(['driver' => 'sqlite', 'path' => $missingSqliteDir]),
    'sqlite config missing directory throws DatabaseException'
);

// Legacy constructor compatibility and MySQL direct driver.
$legacy = new Database($config['host'], $config['user'], $config['pass']);
$legacy->SelectDatabase($config['name']);
check($legacy->Driver() === 'mysql', 'legacy constructor creates mysql facade');
check($legacy->Query('SELECT ? AS label', 'legacy')->FetchArray()['label'] === 'legacy', 'legacy constructor query works');
$legacy->Close();

$driver = new MySqlDriver($config['host'], $config['user'], $config['pass']);
$driver->SelectDatabase($config['name']);
check($driver->Name() === 'mysql', 'MySqlDriver name is mysql');
$directResult = $driver->Query('SELECT ? AS label', ['direct']);
check($directResult instanceof ResultInterface, 'MySqlDriver::Query returns shared ResultInterface');
check($directResult->FetchArray()['label'] === 'direct', 'direct MySQL result FetchArray works');
$directResult->Close();
$directResult->Close();
expectDatabaseException(
    static fn () => $directResult->FetchArray(),
    'closed MySQL ResultInterface throws DatabaseException on reuse',
    'No active query result. Run Query() before fetching rows.'
);
$driver->Close();

$injected = new Database(new MySqlDriver($config['host'], $config['user'], $config['pass']));
$injected->SelectDatabase($config['name']);
check($injected->Query('SELECT 2 AS value')->FetchArray()['value'] == 2, 'facade accepts injected driver');
$injected->Close();

// MySQL contract and metadata checks.
$mysqlDb = Database::FromConfig($config);
$mysqlTable = 'bb_driver_test_' . $suffix;
runContractSuite(
    'mysql',
    $mysqlDb,
    $mysqlTable,
    'CREATE TEMPORARY TABLE ' . $mysqlTable . ' (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, label VARCHAR(64) NOT NULL, number INT NOT NULL) ENGINE=InnoDB',
    'DROP TEMPORARY TABLE IF EXISTS ' . $mysqlTable
);
check($mysqlDb->Close() === true, 'mysql: Close returns true');

$mysqlMetaDb = Database::FromConfig($config);
$mysqlMetaTable = 'bb_meta_test_' . $suffix;
$mysqlUnique = 'uq_' . $suffix;
$mysqlFk = 'fk_' . $suffix;
$mysqlIdx = 'idx_' . $suffix;

try
{
    $mysqlMetaDb->Query(
        'CREATE TABLE ' . $mysqlMetaTable . ' ('
        . 'id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, '
        . 'parent_id INT NULL, '
        . 'label VARCHAR(64) NOT NULL, '
        . 'CONSTRAINT ' . $mysqlUnique . ' UNIQUE (label), '
        . 'CONSTRAINT ' . $mysqlFk . ' FOREIGN KEY (parent_id) REFERENCES ' . $mysqlMetaTable . ' (id)'
        . ') ENGINE=InnoDB'
    );
    $mysqlMetaDb->Query('CREATE INDEX ' . $mysqlIdx . ' ON ' . $mysqlMetaTable . ' (parent_id)');

    runMetadataAssertions('mysql', $mysqlMetaDb, $mysqlMetaTable, $mysqlIdx, $mysqlUnique, $mysqlFk);
}
finally
{
    try
    {
        $mysqlMetaDb->Query('DROP TABLE IF EXISTS ' . $mysqlMetaTable);
    }
    catch (Throwable $ignored)
    {
    }

    $mysqlMetaDb->Close();
}

// SQLite direct driver contract.
$memoryDriver = new SqliteDriver(':memory:');
check($memoryDriver->Name() === 'sqlite', 'sqlite: direct driver name is sqlite');
$memoryResult = $memoryDriver->Query('SELECT ? AS label', ['direct-sqlite']);
check($memoryResult instanceof ResultInterface, 'sqlite: SqliteDriver::Query returns shared ResultInterface');
check($memoryResult->FetchArray()['label'] === 'direct-sqlite', 'sqlite: direct result FetchArray works');
$memoryResult->Close();
$memoryResult->Close();
expectDatabaseException(
    static fn () => $memoryResult->FetchArray(),
    'sqlite: closed ResultInterface throws DatabaseException on reuse',
    'No active query result. Run Query() before fetching rows.'
);
$memoryDriver->Close();

// SQLite file-backed tests.
$sqliteFileName = 'bb_sqlite_test_' . $suffix . '.sqlite';
$sqliteRelativePath = 'app/storage/' . $sqliteFileName;
$sqliteFullPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . $sqliteFileName;
$sqliteCleanupFiles = [
    $sqliteFullPath,
    $sqliteFullPath . '-wal',
    $sqliteFullPath . '-shm',
    $sqliteFullPath . '-journal',
];

$cleanupSqlite = static function () use ($sqliteCleanupFiles): void {
    foreach ($sqliteCleanupFiles as $file)
    {
        if (is_file($file))
            @unlink($file);
    }
};

register_shutdown_function($cleanupSqlite);

try
{
    runSqliteTests($sqliteRelativePath, $sqliteFullPath, $suffix);
}
finally
{
    $cleanupSqlite();
}

if ($failed > 0)
{
    fwrite(STDERR, $failed . ' test(s) failed.' . PHP_EOL);
    exit(1);
}

echo PHP_EOL . 'All database driver tests passed.' . PHP_EOL;
exit(0);
