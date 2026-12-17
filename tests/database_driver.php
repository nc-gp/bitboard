<?php

declare(strict_types=1);

use App\Classes\Database;
use App\Classes\Database\MySqlDriver;
use App\Classes\Database\ResultInterface;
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

function expectDatabaseException(callable $callback, string $message, ?string $expectedMessage = null): void
{
    try
    {
        $callback();
        check(false, $message);
    }
    catch (DatabaseException $e)
    {
        if ($expectedMessage !== null)
        {
            check($e->getMessage() === $expectedMessage, $message . ' (message: ' . $e->getMessage() . ')');
            return;
        }

        check(true, $message);
    }
    catch (Throwable $e)
    {
        check(false, $message . ' (got ' . get_class($e) . ': ' . $e->getMessage() . ')');
    }
}

require dirname(__DIR__) . '/app/config.php';

check(isset($config) && is_array($config), 'app config is available');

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
    static fn () => Database::FromConfig(['driver' => 'sqlite'] + $config),
    'sqlite driver is rejected until implemented'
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

// Legacy constructor compatibility.
$legacy = new Database($config['host'], $config['user'], $config['pass']);
$legacy->SelectDatabase($config['name']);
check($legacy->Driver() === 'mysql', 'legacy constructor creates mysql facade');
check($legacy->Query('SELECT ? AS label', 'legacy')->FetchArray()['label'] === 'legacy', 'legacy constructor query works');
$legacy->Close();

// Direct driver/result contracts.
$driver = new MySqlDriver($config['host'], $config['user'], $config['pass']);
$driver->SelectDatabase($config['name']);
check($driver->Name() === 'mysql', 'MySqlDriver name is mysql');
$directResult = $driver->Query('SELECT ? AS label', ['direct']);
check($directResult instanceof ResultInterface, 'MySqlDriver::Query returns shared ResultInterface');
check($directResult->FetchArray()['label'] === 'direct', 'direct result FetchArray works');
$directResult->Close();
$directResult->Close();
expectDatabaseException(
    static fn () => $directResult->FetchArray(),
    'closed ResultInterface throws DatabaseException on reuse',
    'No active query result. Run Query() before fetching rows.'
);
$driver->Close();

$injected = new Database(new MySqlDriver($config['host'], $config['user'], $config['pass']));
$injected->SelectDatabase($config['name']);
check($injected->Query('SELECT 2 AS value')->FetchArray()['value'] == 2, 'facade accepts injected driver');
$injected->Close();

// Facade query/result behavior against MySQL.
$db = Database::FromConfig($config);
$table = 'bb_driver_test_' . bin2hex(random_bytes(4));
$db->Query('CREATE TEMPORARY TABLE `' . $table . '` (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, label VARCHAR(64) NOT NULL, number INT NOT NULL) ENGINE=InnoDB');

$returned = $db->Query('SELECT ? AS a, ? AS b, ? AS c', 'alpha', 42, 'beta');
check($returned === $db, 'Query returns the facade');
$row = $db->FetchArray();
check($row['a'] === 'alpha' && (int) $row['b'] === 42 && $row['c'] === 'beta', 'variadic parameters bind correctly');

$row = $db->Query('SELECT ? AS a, ? AS b', ['array-one', 7])->FetchArray();
check($row['a'] === 'array-one' && (int) $row['b'] === 7, 'array parameters bind correctly');

$row = $db->Query('SELECT ? AS a, ? AS b, ? AS c', 'mixed', [8, 'array-tail'])->FetchArray();
check($row['a'] === 'mixed' && (int) $row['b'] === 8 && $row['c'] === 'array-tail', 'mixed variadic/array parameters bind correctly');

$db->Query('INSERT INTO `' . $table . '` (label, number) VALUES (?, ?)', 'one', 1);
check((int) $db->LastInsertID() === 1, 'LastInsertID returns inserted id');
check($db->AffectedRows() === 1, 'AffectedRows reports inserted row');

$db->Query('INSERT INTO `' . $table . '` (label, number) VALUES (?, ?)', ['two', 2]);
$db->Query('INSERT INTO `' . $table . '` (label, number) VALUES (?, ?)', 'three', 3);

$db->Query('SELECT id FROM `' . $table . '`');
check($db->NumRows() === 3, 'NumRows reports result rows');

$row = $db->Query('SELECT label, number FROM `' . $table . '` WHERE label = ? LIMIT 1', 'two')->FetchArray();
check(($row['label'] ?? null) === 'two' && (int) ($row['number'] ?? 0) === 2, 'FetchArray returns expected row');

$rows = $db->Query('SELECT label FROM `' . $table . '` ORDER BY id ASC')->FetchAll();
check(count($rows) === 3 && $rows[0]['label'] === 'one' && $rows[1]['label'] === 'two' && $rows[2]['label'] === 'three', 'FetchAll returns all rows in order');

$seen = [];
$callbackRows = $db->Query('SELECT label FROM `' . $table . '` ORDER BY id ASC')->FetchAll(static function (array $row) use (&$seen) {
    $seen[] = $row['label'];
    return count($seen) === 2 ? 'break' : null;
});
check($seen === ['one', 'two'], 'FetchAll callback can break early');
check($callbackRows === [], 'FetchAll with callback returns empty result like before');

$beforeCount = $db->query_count;
$db->Query('SELECT 1 AS value')->FetchArray();
check($db->query_count === $beforeCount + 1, 'query_count increments per successful query');

$beforeCount = $db->query_count;
expectDatabaseException(
    static fn () => $db->Query('SELECT * FROM `bb_missing_' . bin2hex(random_bytes(4)) . '`'),
    'missing table query throws DatabaseException'
);
check($db->query_count === $beforeCount, 'failed query does not increment query_count');
expectDatabaseException(
    static fn () => $db->FetchArray(),
    'failed query leaves no active result',
    'No active query result. Run Query() before fetching rows.'
);

expectDatabaseException(
    static fn () => $db->Query('SELEC FROM'),
    'prepare error throws DatabaseException'
);

$beforeCount = $db->query_count;
expectDatabaseException(
    static fn () => $db->Query('INSERT INTO `' . $table . '` (id, label, number) VALUES (?, ?, ?)', 1, 'duplicate', 9),
    'execute error throws DatabaseException'
);
check($db->query_count === $beforeCount, 'execute failure does not increment query_count');
check((int) $db->Query('SELECT 9 AS value')->FetchArray()['value'] === 9, 'later query works after execute error');

// Closed result reuse.
$db->Query('SELECT 1 AS value')->FetchArray();
expectDatabaseException(
    static fn () => $db->FetchArray(),
    'FetchArray after closed result throws expected message',
    'No active query result. Run Query() before fetching rows.'
);
$db->Query('SELECT 1 AS value')->FetchAll();
expectDatabaseException(
    static fn () => $db->FetchAll(),
    'FetchAll after closed result throws expected message',
    'No active query result. Run Query() before fetching rows.'
);
expectDatabaseException(
    static fn () => $db->AffectedRows(),
    'AffectedRows without active result throws expected message',
    'No active query result. Run Query() before fetching rows.'
);

// Auto-close active result on next Query().
$db->Query('SELECT label FROM `' . $table . '` ORDER BY id ASC');
$rows = $db->Query('SELECT label FROM `' . $table . '` ORDER BY id ASC')->FetchAll();
check(count($rows) === 3, 'new Query closes previous result');

// Transactions.
$db->Query('DELETE FROM `' . $table . '`');
check($db->BeginTransaction() === true, 'BeginTransaction returns true');
$db->Query('INSERT INTO `' . $table . '` (label, number) VALUES (?, ?)', 'rollback', 100);
check($db->RollBack() === true, 'RollBack returns true');
$count = (int) $db->Query('SELECT COUNT(*) AS total FROM `' . $table . '`')->FetchArray()['total'];
check($count === 0, 'RollBack discards inserted row');

check($db->BeginTransaction() === true, 'second BeginTransaction returns true');
$db->Query('INSERT INTO `' . $table . '` (label, number) VALUES (?, ?)', 'commit', 101);
check($db->Commit() === true, 'Commit returns true');
$count = (int) $db->Query('SELECT COUNT(*) AS total FROM `' . $table . '`')->FetchArray()['total'];
check($count === 1, 'Commit persists inserted row');

// Close releases active result/connection cleanly.
$db->Query('SELECT 1 AS value');
$db->Query('DROP TEMPORARY TABLE IF EXISTS `' . $table . '`');
check($db->Close() === true, 'Close returns true');

if ($failed > 0)
{
    fwrite(STDERR, $failed . ' test(s) failed.' . PHP_EOL);
    exit(1);
}

echo PHP_EOL . 'All database driver tests passed.' . PHP_EOL;
exit(0);
