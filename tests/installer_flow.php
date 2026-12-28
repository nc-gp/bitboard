<?php

declare(strict_types=1);

$driverArg = $argv[1] ?? 'all';
$scenario = $argv[2] ?? 'examples';
$sourceRoot = dirname(__DIR__);

if (in_array($driverArg, ['-h', '--help'], true))
{
    echo 'Usage: php tests/installer_flow.php [sqlite|mysql|all] [examples|noexamples]' . PHP_EOL;
    exit(0);
}

if (!in_array($driverArg, ['sqlite', 'mysql', 'all'], true) || !in_array($scenario, ['examples', 'noexamples'], true))
{
    fwrite(STDERR, 'Usage: php tests/installer_flow.php [sqlite|mysql|all] [examples|noexamples]' . PHP_EOL);
    exit(2);
}

if ($driverArg === 'all')
{
    foreach (['sqlite', 'mysql'] as $childDriver)
    {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($childDriver) . ' ' . escapeshellarg($scenario);
        passthru($command, $code);

        if ($code !== 0)
            exit($code);
    }

    echo PHP_EOL . 'All installer flow tests passed for sqlite and mysql.' . PHP_EOL;
    exit(0);
}

$driver = $driverArg;
$includeExamples = $scenario === 'examples';

$failed = 0;
function check(bool $condition, string $message): void
{
    global $failed;
    if ($condition) { echo 'ok - ' . $message . PHP_EOL; return; }
    $failed++;
    fwrite(STDERR, 'FAIL - ' . $message . PHP_EOL);
}

function copyProject(string $source, string $dest): void
{
    $skip = ['.git', '.github', 'dumps', 'tests', 'docs', 'README.md', 'TODO.md', 'cntlines.py', 'ELEMENTS.html', 'LICENSE', 'install-preview.php'];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $item)
    {
        $path = $item->getPathname();
        $relative = str_replace('\\', '/', substr($path, strlen($source) + 1));

        if (in_array($relative, ['app/config.php', 'app/install/lock', 'app/install/step'], true))
            continue;

        if ($relative === 'app/storage' || str_starts_with($relative, 'app/storage/'))
            continue;

        if (str_starts_with($relative, 'themes/'))
        {
            $themeName = explode('/', $relative)[1] ?? '';

            if (!in_array($themeName, ['default', '_admin'], true))
                continue;
        }

        $skipThis = false;
        foreach ($skip as $skipName)
        {
            if ($relative === $skipName || str_starts_with($relative, $skipName . '/'))
            {
                $skipThis = true;
                break;
            }
        }
        if ($skipThis)
            continue;

        $target = $dest . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if ($item->isDir())
        {
            if (!is_dir($target))
                mkdir($target, 0777, true);
        }
        else
        {
            if (!is_dir(dirname($target)))
                mkdir(dirname($target), 0777, true);
            copy($path, $target);
        }
    }

    foreach (['attachments', 'backups', 'logs', 'mail', 'mods'] as $dir)
    {
        $target = $dest . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . $dir;
        if (!is_dir($target))
            mkdir($target, 0777, true);
    }
}

function removeTree(string $path): void
{
    if (!is_dir($path))
        return;

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item)
    {
        if ($item->isDir())
            @rmdir($item->getPathname());
        else
            @unlink($item->getPathname());
    }

    @rmdir($path);
}

function curlRequest(string $method, string $url, string $cookieJar, ?array $postFields = null, bool $follow = true, array $headers = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_MAXREDIRS => 8,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_COOKIEJAR => $cookieJar,
        CURLOPT_COOKIEFILE => $cookieJar,
        CURLOPT_CUSTOMREQUEST => $method,
    ]);
    if ($headers !== [])
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    if ($postFields !== null) {
        $hasFile = false;
        foreach ($postFields as $value) {
            if ($value instanceof CURLFile) {
                $hasFile = true;
                break;
            }
        }
        curl_setopt($ch, CURLOPT_POSTFIELDS, $hasFile ? $postFields : http_build_query($postFields));
    }

    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $effectiveUrl = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    $error = curl_error($ch);
    curl_close($ch);

    if ($raw === false)
        return ['status' => 0, 'headers' => '', 'body' => '', 'url' => $effectiveUrl, 'error' => $error];

    return [
        'status' => $status,
        'headers' => substr($raw, 0, $headerSize),
        'body' => substr($raw, $headerSize),
        'url' => $effectiveUrl,
        'error' => $error,
    ];
}

function curlJson(string $url, string $cookieJar, array $payload, string $csrfToken): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_COOKIEJAR => $cookieJar,
        CURLOPT_COOKIEFILE => $cookieJar,
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'X-CSRF-Token: ' . $csrfToken,
        ],
    ]);

    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($raw === false)
        return ['status' => 0, 'headers' => '', 'body' => '', 'error' => $error];

    return [
        'status' => $status,
        'headers' => substr($raw, 0, $headerSize),
        'body' => substr($raw, $headerSize),
        'error' => $error,
    ];
}

function extractCsrf(string $html): string
{
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/i', $html, $m))
        return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    if (preg_match('/name="csrf-token"\s+content="([^"]+)"/i', $html, $m))
        return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    return '';
}

function findFreePort(): int
{
    $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

    if ($socket === false)
        return random_int(20000, 40000);

    $name = stream_socket_get_name($socket, false);
    fclose($socket);

    if (is_string($name) && strrpos($name, ':') !== false)
        return (int) substr($name, strrpos($name, ':') + 1);

    return random_int(20000, 40000);
}

function runCli(array $args, string $cwd): array
{
    $cmd = implode(' ', array_map('escapeshellarg', $args));
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($proc))
        return ['code' => 1, 'out' => '', 'err' => 'Unable to start process'];
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return ['code' => $code, 'out' => (string) $out, 'err' => (string) $err];
}

$suffix = bin2hex(random_bytes(4));
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bb_installer_flow_' . $driver . '_' . $suffix;
$copy = $work . DIRECTORY_SEPARATOR . 'site';
if (is_dir($work))
    removeTree($work);
mkdir($copy, 0777, true);
copyProject($sourceRoot, $copy);

foreach (['app/install/lock', 'app/install/step', 'app/config.php'] as $remove)
{
    $p = $copy . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $remove);
    if (is_file($p)) @unlink($p);
}
$sqliteRel = 'app/storage/install_' . $suffix . '.sqlite';
$sqliteAbs = $copy . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sqliteRel);
foreach ([$sqliteAbs, $sqliteAbs . '-wal', $sqliteAbs . '-shm', $sqliteAbs . '-journal'] as $f)
{
    if (is_file($f)) @unlink($f);
}

if ($driver === 'sqlite')
{
    $seedPdo = new PDO('sqlite:' . str_replace('\\', '/', $sqliteAbs));
    $seedPdo->exec('CREATE TABLE existing_probe (id INTEGER PRIMARY KEY)');
    $seedPdo = null;
}

$config = ['host' => 'localhost', 'user' => 'root', 'pass' => '', 'name' => 'bitboard'];
if (is_file($sourceRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'config.php'))
    require $sourceRoot . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'config.php';

foreach (['host' => 'BB_TEST_MYSQL_HOST', 'user' => 'BB_TEST_MYSQL_USER', 'pass' => 'BB_TEST_MYSQL_PASS'] as $key => $envName)
{
    $envValue = getenv($envName);

    if ($envValue !== false)
        $config[$key] = $envValue;
}

$sourceConfig = [
    'host' => (string) ($config['host'] ?? 'localhost'),
    'user' => (string) ($config['user'] ?? 'root'),
    'pass' => (string) ($config['pass'] ?? ''),
    'name' => (string) ($config['name'] ?? 'bitboard'),
];
if (function_exists('mysqli_report'))
    mysqli_report(MYSQLI_REPORT_OFF);
$mysqlName = 'bb_install_test_' . $suffix;

if ($driver === 'mysql')
{
    $admin = new mysqli($sourceConfig['host'], $sourceConfig['user'], $sourceConfig['pass']);
    if (!$admin->connect_errno)
    {
        $admin->query('DROP DATABASE IF EXISTS ' . $mysqlName);
        $admin->close();
    }
}

$router = $copy . DIRECTORY_SEPARATOR . 'router.php';
file_put_contents($router, <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = is_string($path) ? $path : '/';
if ($path === '/api' || str_starts_with($path, '/api/')) {
    $_SERVER['SCRIPT_NAME'] = '/api.php';
    $_GET['data'] = 'api' . substr($path, 4);
    require __DIR__ . '/api.php';
    return true;
}
if (preg_match('#^/app(?:/|$)#', $path)) {
    http_response_code(403);
    exit;
}
if ($path !== '/' && is_file(__DIR__ . $path)) {
    return false;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
unset($_GET['action']);
if ($path === '/sitemap.xml') {
    $_GET['action'] = 'sitemap';
} elseif ($path === '/feed.xml') {
    $_GET['action'] = 'feed';
} elseif ($path !== '/') {
    $_GET['action'] = ltrim($path, '/');
}
require __DIR__ . '/index.php';
return true;
PHP);

$port = findFreePort();
$baseUrl = 'http://127.0.0.1:' . $port . '/';
$serverLog = $copy . DIRECTORY_SEPARATOR . 'server.log';
$proc = proc_open(
    [PHP_BINARY, '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0', '-d', 'opcache.revalidate_freq=0', '-S', '127.0.0.1:' . $port, '-t', $copy, $router],
    [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']],
    $pipes,
    $copy
);
if (!is_resource($proc))
    throw new RuntimeException('Unable to start server');

$ready = false;
for ($i = 0; $i < 80; $i++)
{
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($fp) { fclose($fp); $ready = true; break; }
    usleep(100000);
}
if (!$ready)
{
    @proc_terminate($proc, 9);
    @proc_close($proc);
    throw new RuntimeException('Server not ready: ' . @file_get_contents($serverLog));
}

$jar = $work . DIRECTORY_SEPARATOR . 'cookies.txt';

try
{
    $res = curlRequest('GET', $baseUrl, $jar);
    check($res['status'] === 200 && str_contains($res['body'], 'Welcome'), $driver . ' installer: step 1 renders');
    $csrf = extractCsrf($res['body']);

    $res = curlRequest('POST', $baseUrl, $jar, ['step' => 1, 'csrf_token' => $csrf]);
    check($res['status'] === 200 && str_contains($res['body'], 'Requirements'), $driver . ' installer: step 2 renders');
    $csrf = extractCsrf($res['body']);
    check(str_contains($res['body'], 'PDO SQLite'), $driver . ' installer: requirements list PDO SQLite');

    $res = curlRequest('POST', $baseUrl, $jar, ['step' => 2, 'csrf_token' => $csrf]);
    check($res['status'] === 200 && str_contains($res['body'], 'name="driver"'), $driver . ' installer: step 3 renders driver selector');
    $csrf = extractCsrf($res['body']);

    $step3 = [
        'step' => 3,
        'csrf_token' => $csrf,
        'driver' => $driver,
    ];
    if ($driver === 'sqlite')
        $step3['path'] = $sqliteRel;
    else
    {
        $step3['host'] = $sourceConfig['host'];
        $step3['username'] = $sourceConfig['user'];
        $step3['password'] = $sourceConfig['pass'];
        $step3['name'] = $mysqlName;
    }

    if ($driver === 'sqlite')
    {
        $resExisting = curlRequest('POST', $baseUrl, $jar, ['step' => 3, 'csrf_token' => $csrf, 'driver' => 'sqlite', 'path' => $sqliteRel]);
        check($resExisting['status'] === 200 && str_contains($resExisting['body'], 'already exists'), $driver . ' installer: existing non-empty SQLite file is rejected');
        check(!is_file($copy . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'config.php'), $driver . ' installer: rejected SQLite path does not write config');
        $probePdo = new PDO('sqlite:' . str_replace('\\', '/', $sqliteAbs));
        $probe = (int) $probePdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'existing_probe'")->fetchColumn();
        $probePdo = null;
        check($probe === 1, $driver . ' installer: rejected existing SQLite file is left untouched');
        foreach ([$sqliteAbs, $sqliteAbs . '-wal', $sqliteAbs . '-shm', $sqliteAbs . '-journal'] as $f)
        {
            if (is_file($f)) @unlink($f);
        }
        $csrf = extractCsrf($resExisting['body']);
    }

    check(str_contains($res['body'], 'class="installer-select"') && str_contains($res['body'], 'data-driver-group="sqlite"'), $driver . ' installer: step 3 renders styled driver selector and driver groups');

    $res = curlRequest('POST', $baseUrl, $jar, $step3);
    check($res['status'] === 200 && str_contains($res['body'], 'Create your administrator'), $driver . ' installer: step 4 renders after database setup');
    if ($res['status'] !== 200 || !str_contains($res['body'], 'Create your administrator'))
        echo substr($res['body'], 0, 800) . "\n";
    $csrf = extractCsrf($res['body']);

    $res = curlRequest('POST', $baseUrl, $jar, [
        'step' => 4,
        'csrf_token' => $csrf,
        'username' => 'installadmin',
        'email' => 'installadmin@example.test',
        'password' => 'InstallPass1!',
    ]);
    check($res['status'] === 200 && str_contains($res['body'], 'Name your forum'), $driver . ' installer: step 5 renders after admin creation');
    if ($res['status'] !== 200 || !str_contains($res['body'], 'Name your forum'))
        echo substr($res['body'], 0, 800) . "\n";
    check(str_contains($res['body'], 'name="example_content"'), $driver . ' installer: step 5 renders optional example content checkbox');
    $csrf = extractCsrf($res['body']);

    $step5 = [
        'step' => 5,
        'csrf_token' => $csrf,
        'name' => 'Installed Flow Forum',
        'description' => 'Installed through HTTP installer test',
        'admin_path' => 'admin',
    ];
    if ($includeExamples)
        $step5['example_content'] = '1';

    $res = curlRequest('POST', $baseUrl, $jar, $step5);
    check($res['status'] === 200 && str_contains($res['body'], 'You\'re ready to go live'), $driver . ' installer: step 6 renders after forum setup');
    if ($res['status'] !== 200 || !str_contains($res['body'], 'You\'re ready to go live'))
        echo substr($res['body'], 0, 800) . "\n";
    $csrf = extractCsrf($res['body']);

    $res = curlRequest('POST', $baseUrl, $jar, ['step' => 6, 'csrf_token' => $csrf]);
    check($res['status'] === 200 && str_contains($res['body'], 'Installed Flow Forum'), $driver . ' installer: finish redirects to installed forum');
    if ($res['status'] !== 200 || !str_contains($res['body'], 'Installed Flow Forum'))
        echo substr($res['body'], 0, 800) . "\n";

    $configFile = $copy . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'config.php';
    check(is_file($configFile), $driver . ' installer: app/config.php is written');
    $configText = (string) @file_get_contents($configFile);
    if ($driver === 'sqlite')
    {
        check(str_contains($configText, '$config["driver"] = \'sqlite\';'), $driver . ' installer: config selects sqlite driver');
        check(str_contains($configText, $sqliteRel), $driver . ' installer: config stores relative sqlite path');
        check(is_file($sqliteAbs), $driver . ' installer: sqlite database file exists');
    }
    else
    {
        check(str_contains($configText, var_export($mysqlName, true)), $driver . ' installer: config stores mysql database name');
        check(!str_contains($configText, 'driver'), $driver . ' installer: mysql config remains legacy-compatible');
    }
    check(is_file($copy . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'install' . DIRECTORY_SEPARATOR . 'lock'), $driver . ' installer: lock file is written');
    check(!is_file($copy . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'install' . DIRECTORY_SEPARATOR . 'step'), $driver . ' installer: step file is removed');

    // Query-count debug comment: hidden by default, emitted when debug is on.
    $res = curlRequest('GET', $baseUrl . 'login', $jar);
    check($res['status'] === 200 && !str_contains($res['body'], '<!-- queries:'), $driver . ' installer: query count comment is hidden when debug is off');

    $debugConfig = preg_replace('/\?>\s*$/', "\$config['debug'] = true;\n\n?>\n", $configText, 1);
    check(is_string($debugConfig), $driver . ' installer: config can enable debug for query count test');

    if (is_string($debugConfig))
        file_put_contents($configFile, $debugConfig);

    $res = null;
    $queryMatch = [];
    $queryCommentMatched = 0;

    // Built-in server opcache can revalidate a rewritten config after a short delay.
    for ($attempt = 0; $attempt < 6; $attempt++)
    {
        $res = curlRequest('GET', $baseUrl . 'login', $jar);
        $queryCommentMatched = preg_match('/<!-- queries: (\d+) -->/', $res['body'], $queryMatch);

        if ($res['status'] === 200 && $queryCommentMatched === 1 && (int) ($queryMatch[1] ?? 0) > 0)
            break;

        usleep(400000);
    }

    check(
        $res !== null && $res['status'] === 200 && $queryCommentMatched === 1 && (int) ($queryMatch[1] ?? 0) > 0,
        $driver . ' installer: query count comment is emitted when debug is on'
    );

    // Verify the installed database through the copy's own classes.
    require $copy . DIRECTORY_SEPARATOR . 'auto_loader.php';
    $testConfig = $driver === 'sqlite'
        ? ['driver' => 'sqlite', 'path' => $sqliteRel]
        : ['driver' => 'mysql', 'host' => $sourceConfig['host'], 'user' => $sourceConfig['user'], 'pass' => $sourceConfig['pass'], 'name' => $mysqlName];
    $db = App\Classes\Database::FromConfig($testConfig);

    $settings = $db->Query("SELECT forum_name, admin_path FROM bit_settings WHERE settings_key = 'core'")->FetchArray();
    check(($settings['forum_name'] ?? '') === 'Installed Flow Forum', $driver . ' installer: forum settings are saved');
    check(($settings['admin_path'] ?? '') === 'admin', $driver . ' installer: admin path is saved');

    $admin = $db->Query('SELECT id, is_system, email_verified_at FROM bit_accounts WHERE username = ? LIMIT 1', 'installadmin')->FetchArray();
    check(!empty($admin) && !empty($admin['email_verified_at']) && (int) ($admin['is_system'] ?? 0) === 0, $driver . ' installer: admin account is created and verified');

    $thread = $db->Query('SELECT id FROM bit_threads ORDER BY id ASC LIMIT 1')->FetchArray();
    check(!empty($thread), $driver . ' installer: welcome thread is seeded');

    $exampleThreadID = 0;
    $generalForumID = 0;
    $bugsSubforumID = 0;
    $adminRow = $db->Query('SELECT id FROM bit_accounts WHERE username = ? LIMIT 1', 'installadmin')->FetchArray();
    $adminID = (int) ($adminRow['id'] ?? 0);

    if ($includeExamples)
    {
        $exampleCounts = [
            'bit_categories' => 2,
            'bit_forums' => 4,
            'bit_subforums' => 1,
            'bit_threads' => 10,
            'bit_posts' => 15,
        ];
        foreach ($exampleCounts as $table => $expected)
        {
            $row = $db->Query('SELECT COUNT(*) AS total FROM ' . $table)->FetchArray();
            check((int) ($row['total'] ?? 0) === $expected, $driver . ' installer: example seed has ' . $expected . ' row(s) in ' . $table);
        }

        $exampleThread = $db->Query('SELECT id, user_id FROM bit_threads WHERE thread_title = ? LIMIT 1', 'What are you working on this week?')->FetchArray();
        check(!empty($exampleThread) && (int) ($exampleThread['user_id'] ?? 0) === $adminID, $driver . ' installer: example threads are authored by the first administrator');
        $exampleReplies = $db->Query('SELECT COUNT(*) AS total FROM bit_posts WHERE thread_id = ?', (int) ($exampleThread['id'] ?? 0))->FetchArray();
        check((int) ($exampleReplies['total'] ?? 0) === 4, $driver . ' installer: example thread has seeded replies');
        $exampleMembers = $db->Query("SELECT id, username, is_system, email_verified_at, bio FROM bit_accounts WHERE username IN ('alice','bruno','casey','daria') ORDER BY username ASC")->FetchAll();
        $exampleMembersValid = count($exampleMembers) === 4;
        foreach ($exampleMembers as $memberRow)
        {
            if ((int) ($memberRow['is_system'] ?? 1) !== 0 || empty($memberRow['email_verified_at']) || trim((string) ($memberRow['bio'] ?? '')) === '')
                $exampleMembersValid = false;
        }
        check($exampleMembersValid, $driver . ' installer: example member accounts are verified and ready for mentions');
        $exampleAliceID = 0;
        foreach ($exampleMembers as $memberRow)
        {
            if (($memberRow['username'] ?? '') === 'alice')
                $exampleAliceID = (int) $memberRow['id'];
        }
        $memberThread = $db->Query('SELECT user_id, thread_content FROM bit_threads WHERE thread_title = ? LIMIT 1', 'Which tools do you use every day?')->FetchArray();
        check(
            !empty($memberThread) && (int) ($memberThread['user_id'] ?? 0) === $exampleAliceID && str_contains((string) ($memberThread['thread_content'] ?? ''), '@bruno'),
            $driver . ' installer: example member thread is authored by an example member with a mention'
        );
        $generalForum = $db->Query('SELECT id FROM bit_forums WHERE forum_name = ? LIMIT 1', 'General Discussion')->FetchArray();
        $bugsSubforum = $db->Query('SELECT id FROM bit_subforums WHERE subforum_name = ? LIMIT 1', 'Bug Reports')->FetchArray();
        $exampleThreadID = (int) ($exampleThread['id'] ?? 0);
        $generalForumID = (int) ($generalForum['id'] ?? 0);
        $bugsSubforumID = (int) ($bugsSubforum['id'] ?? 0);
    }
    else
    {
        $minimalCounts = [
            'bit_categories' => 1,
            'bit_forums' => 1,
            'bit_subforums' => 0,
            'bit_threads' => 1,
            'bit_posts' => 0,
        ];
        foreach ($minimalCounts as $table => $expected)
        {
            $row = $db->Query('SELECT COUNT(*) AS total FROM ' . $table)->FetchArray();
            check((int) ($row['total'] ?? 0) === $expected, $driver . ' installer: unchecked example content leaves ' . $expected . ' row(s) in ' . $table);
        }
        $exampleForum = $db->Query('SELECT id FROM bit_forums WHERE forum_name = ? LIMIT 1', 'General Discussion')->FetchArray();
        check(empty($exampleForum), $driver . ' installer: unchecked example content does not create example forums');
    }

    $migrationCount = $db->Query('SELECT COUNT(*) AS total FROM bit_migrations')->FetchArray();
    check((int) ($migrationCount['total'] ?? 0) === 13, $driver . ' installer: baseline migrations are recorded');
    $baselineRow = $db->Query('SELECT name FROM bit_migrations WHERE version = 1')->FetchArray();
    check(($baselineRow['name'] ?? '') === 'initial schema', $driver . ' installer: baseline migration metadata is stored');
    $resetAttemptsRow = $db->Query('SELECT name FROM bit_migrations WHERE version = 2')->FetchArray();
    check(($resetAttemptsRow['name'] ?? '') === 'password reset attempts', $driver . ' installer: password reset migration is recorded');
    $floodRow = $db->Query('SELECT name FROM bit_migrations WHERE version = 3')->FetchArray();
    check(($floodRow['name'] ?? '') === 'flood control', $driver . ' installer: flood control migration is recorded');
    $db->Close();

    // Login with the installed admin via HTTP.
    $res = curlRequest('GET', $baseUrl . 'login', $jar);
    $csrf = extractCsrf($res['body']);
    $res = curlRequest('POST', $baseUrl . 'login/process', $jar, [
        'username' => 'installadmin',
        'password' => 'InstallPass1!',
        'csrf_token' => $csrf,
    ], false);
    check(in_array($res['status'], [302, 303], true), $driver . ' installer: installed admin can log in');

    // Security: admin API checks fresh permissions and ban state; limited admins cannot manage settings sections.
    $res = curlRequest('GET', $baseUrl, $jar);
    $apiCsrf = extractCsrf($res['body']);
    check($res['status'] === 200 && $apiCsrf !== '', $driver . ' security: admin page exposes CSRF token for API checks');

    // Admin panel sections render through the section classes without PHP errors.
    $adminSections = [
        'admin' => 'home',
        'admin/settings' => 'settings',
        'admin/categories' => 'categories',
        'admin/forums' => 'forums',
        'admin/prefixes' => 'prefixes',
        'admin/ranks' => 'ranks',
        'admin/users' => 'users',
        'admin/bans' => 'bans',
        'admin/audit' => 'audit',
        'admin/themes' => 'themes',
        'admin/mods' => 'mods',
    ];

    foreach ($adminSections as $adminRoute => $templateMarker)
    {
        $res = curlRequest('GET', $baseUrl . $adminRoute, $jar);
        $hasErrors = preg_match('/(Fatal error|Uncaught|Parse error|PHP Warning|PHP Notice|PHP Deprecated)/i', $res['body']) === 1;
        check(
            $res['status'] === 200 && !$hasErrors && str_contains($res['body'], '<!-- start: ' . $templateMarker . ' -->'),
            $driver . ' admin: ' . $adminRoute . ' renders without PHP errors'
        );
    }

    $res = curlRequest('GET', $baseUrl . 'admin/audit/export', $jar);
    check(
        $res['status'] === 200 && stripos($res['headers'], 'Content-Type: text/csv') !== false && str_contains($res['body'], 'ID,Created'),
        $driver . ' admin: audit export returns CSV'
    );

    // Mention autocomplete endpoint and member hover cards.
    $res = curlRequest('GET', $baseUrl . 'mentions?q=install', $jar);
    $mentionPayload = json_decode($res['body'], true);
    check(
        $res['status'] === 200 && is_array($mentionPayload)
            && in_array('installadmin', array_column($mentionPayload['users'] ?? [], 'username'), true),
        $driver . ' mentions: autocomplete endpoint returns matching members'
    );
    $res = curlRequest('GET', $baseUrl . 'mentions?q=', $jar);
    $mentionAll = json_decode($res['body'], true);
    check(
        $res['status'] === 200 && is_array($mentionAll) && count($mentionAll['users'] ?? []) > 0,
        $driver . ' mentions: empty query returns suggested members'
    );
    $guestJar = $work . DIRECTORY_SEPARATOR . 'guest-cookies.txt';
    $res = curlRequest('GET', $baseUrl . 'mentions?q=install', $guestJar);
    check($res['status'] === 401, $driver . ' mentions: autocomplete requires login');
    @unlink($guestJar);
    if ($includeExamples)
    {
        $res = curlRequest('GET', $baseUrl . 'mentions?q=ali', $jar);
        $alicePayload = json_decode($res['body'], true);
        $aliceResult = $alicePayload['users'][0] ?? [];
        check(
            $res['status'] === 200 && ($aliceResult['username'] ?? '') === 'alice',
            $driver . ' mentions: autocomplete returns seeded example member'
        );
        $res = curlRequest('GET', $baseUrl . 'hover/member/' . (int) ($aliceResult['id'] ?? 0), $jar);
        check(
            $res['status'] === 200 && str_contains($res['body'], 'bb-hover-member') && str_contains($res['body'], 'Front-end tinkerer'),
            $driver . ' hover: seeded example member profile renders in the hover card'
        );
    }
    $res = curlRequest('GET', $baseUrl . 'hover/member/' . $adminID, $jar);
    check($res['status'] === 200 && str_contains($res['body'], 'bb-hover-member'), $driver . ' hover: member hover card still renders');
    $res = curlRequest('GET', $baseUrl . 'hover/thread/1', $jar);
    check($res['status'] === 404, $driver . ' hover: thread preview endpoint is removed');

    // Dedicated mod settings page renders grouped fields and saves back to the page.
    $res = curlRequest('GET', $baseUrl . 'admin/mods', $jar);
    check(str_contains($res['body'], 'admin/mods/settings/social-login'), $driver . ' admin: mods page links to the settings page');
    $res = curlRequest('GET', $baseUrl . 'admin/mods/settings/social-login', $jar);
    $hasErrors = preg_match('/(Fatal error|Uncaught|Parse error|PHP Warning|PHP Notice|PHP Deprecated)/i', $res['body']) === 1;
    check(
        $res['status'] === 200 && !$hasErrors
            && str_contains($res['body'], '<!-- start: mod_settings -->')
            && str_contains($res['body'], 'id="mod-settings-group-discord"')
            && str_contains($res['body'], 'id="mod-settings-group-google"')
            && str_contains($res['body'], 'id="mod-settings-group-github"')
            && str_contains($res['body'], 'admin-mod-settings-nav')
            && !str_contains($res['body'], '{t:'),
        $driver . ' admin: mod settings page renders grouped provider sections'
    );
    $res = curlRequest('POST', $baseUrl . 'admin/mods/settings/social-login', $jar, [
        'csrf_token' => $apiCsrf,
        'settings' => [
            'discord_client_id' => '', 'discord_client_secret' => '', 'discord_redirect_uri' => '', 'discord_allow_signup' => '1',
            'google_client_id' => '', 'google_client_secret' => '', 'google_redirect_uri' => '', 'google_allow_signup' => '1',
            'github_client_id' => '', 'github_client_secret' => '', 'github_redirect_uri' => '', 'github_allow_signup' => '1',
        ],
    ], false);
    $location = '';
    if (preg_match('/^Location:\s*(.+)$/mi', $res['headers'], $match) === 1)
        $location = trim($match[1]);
    check(
        in_array($res['status'], [302, 303], true) && str_ends_with(rtrim($location, '/'), '/admin/mods/settings/social-login'),
        $driver . ' admin: mod settings save redirects back to the settings page'
    );
    $savedModSettings = json_decode((string) @file_get_contents($copy . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'mods' . DIRECTORY_SEPARATOR . 'social-login.json'), true);
    check(
        is_array($savedModSettings)
            && ($savedModSettings['discord_allow_signup'] ?? null) === true
            && array_key_exists('github_redirect_uri', $savedModSettings),
        $driver . ' admin: mod settings save persists all fields'
    );

    $securityDb = App\Classes\Database::FromConfig($testConfig);

    $mentionHtml = App\Forum\Controllers\MentionController::Link($securityDb, '<p>Hello @installadmin</p>');
    check(
        str_contains($mentionHtml, 'class="mention"') && str_contains($mentionHtml, 'data-hover-card="member"'),
        $driver . ' mentions: rendered mention links carry member hover-card hooks'
    );

    $settingsRow = $securityDb->Query("SELECT * FROM bit_settings WHERE settings_key = 'core'")->FetchArray();
    $apiRes = curlJson($baseUrl . 'api/settings', $jar, [
        'forumname' => (string) $settingsRow['forum_name'],
        'forumdesc' => (string) $settingsRow['forum_description'],
        'forumonline' => (string) $settingsRow['forum_online_msg'],
        'online' => (int) $settingsRow['forum_online'],
        'forum_force_login' => (int) $settingsRow['forum_force_login'],
        'forum_credits' => (int) $settingsRow['forum_credits'],
        'forum_locale' => (string) $settingsRow['forum_locale'],
        'forum_timezone' => (string) $settingsRow['forum_timezone'],
    ], $apiCsrf);
    $apiDecoded = json_decode($apiRes['body'], true);
    check(
        $apiRes['status'] === 200 && is_array($apiDecoded) && ($apiDecoded['code'] ?? 0) === 200,
        $driver . ' security: authenticated admin API request succeeds' . ($apiRes['status'] !== 200 ? ' (status=' . $apiRes['status'] . ', body=' . substr($apiRes['body'], 0, 200) . ')' : '')
    );
    check(
        stripos($apiRes['headers'], 'X-Content-Type-Options: nosniff') !== false
            && stripos($apiRes['headers'], 'X-Frame-Options: SAMEORIGIN') !== false
            && stripos($apiRes['headers'], 'Referrer-Policy: strict-origin-when-cross-origin') !== false,
        $driver . ' security: admin API sends hardening headers'
    );

    App\Forum\Controllers\BanController::Create($securityDb, $adminID, $adminID, 'Installer flow security test', 1);
    $apiRes = curlJson($baseUrl . 'api/settings', $jar, [], $apiCsrf);
    check($apiRes['status'] === 403, $driver . ' security: banned admin is rejected by admin API');
    $res = curlRequest('GET', $baseUrl . 'banned', $jar);
    check(
        $res['status'] === 200
            && preg_match('/<form[^>]*action="[^"]*logout"[^>]*method="post"/i', $res['body']) === 1
            && str_contains($res['body'], 'csrf_token'),
        $driver . ' security: banned page renders POST logout form with CSRF token'
    );
    $securityDb->Query('DELETE FROM bit_user_bans WHERE user_id = ? AND reason = ?', $adminID, 'Installer flow security test');

    $rankRow = $securityDb->Query('SELECT r.id, r.rank_flags FROM bit_accounts AS a JOIN bit_ranks AS r ON r.id = a.rank_id WHERE a.id = ? LIMIT 1', $adminID)->FetchArray();
    $adminRankID = (int) ($rankRow['id'] ?? 0);
    $originalFlags = (int) ($rankRow['rank_flags'] ?? 0);
    check($adminRankID > 0, $driver . ' security: admin rank is available for permission test');

    $securityDb->Query('UPDATE bit_ranks SET rank_flags = ? WHERE id = ?', $originalFlags & ~App\Classes\Permissions::MANAGING_SETTINGS, $adminRankID);
    $apiRes = curlJson($baseUrl . 'api/settings', $jar, [], $apiCsrf);
    check($apiRes['status'] === 403, $driver . ' security: API rejects revoked permissions without a page refresh');
    $securityDb->Query('UPDATE bit_ranks SET rank_flags = ? WHERE id = ?', $originalFlags, $adminRankID);

    // Security: a limited admin cannot reach or mutate settings-managed sections.
    App\Forum\Controllers\RankController::Create($securityDb, 'Limited Admin', '{username}', App\Classes\Permissions::VIEWING_FORUM | App\Classes\Permissions::ADMIN_PANEL_ACCESS, 60);
    $limitedRankID = App\Forum\Controllers\RankController::GetIDByName($securityDb, 'Limited Admin');
    App\Forum\Controllers\AccountController::Create($securityDb, 'limitedadmin', App\Classes\PasswordUtils::GetHash('LimitedPass1!'), 'limited@example.test', $limitedRankID);
    $limitedUserID = (int) $securityDb->LastInsertID();
    $securityDb->Query('UPDATE bit_accounts SET email_verified_at = ? WHERE id = ?', App\Classes\Timezone::StorageNow(), $limitedUserID);
    $categoryCountBefore = (int) ($securityDb->Query('SELECT COUNT(*) AS total FROM bit_categories')->FetchArray()['total'] ?? 0);

    $limitedJar = $work . DIRECTORY_SEPARATOR . 'limited-cookies.txt';
    $res = curlRequest('GET', $baseUrl . 'login', $limitedJar);
    $limitedCsrf = extractCsrf($res['body']);
    $res = curlRequest('POST', $baseUrl . 'login/process', $limitedJar, [
        'username' => 'limitedadmin',
        'password' => 'LimitedPass1!',
        'csrf_token' => $limitedCsrf,
    ], false);
    $limitedLoginLocation = '';
    if (preg_match('/^Location:\s*(.+)$/mi', $res['headers'], $match) === 1)
        $limitedLoginLocation = trim($match[1]);
    check(
        in_array($res['status'], [302, 303], true) && !str_ends_with(rtrim($limitedLoginLocation, '/'), '/login'),
        $driver . ' security: limited admin can sign in' . (str_ends_with(rtrim($limitedLoginLocation, '/'), '/login') ? ' (status=' . $res['status'] . ', location=' . $limitedLoginLocation . ')' : '')
    );

    $res = curlRequest('GET', $baseUrl . 'admin', $limitedJar);
    $limitedAdminPath = (string) parse_url($res['url'], PHP_URL_PATH);
    check($res['status'] === 200 && str_ends_with(rtrim($limitedAdminPath, '/'), '/admin'), $driver . ' security: limited admin can open the dashboard');
    check(
        preg_match('/<form[^>]*action="[^"]*logout"[^>]*method="post"/i', $res['body']) === 1
            && str_contains($res['body'], 'admin-topbar-form'),
        $driver . ' security: admin layout renders POST logout form'
    );
    $limitedCsrf = extractCsrf($res['body']);

    $res = curlRequest('GET', $baseUrl . 'admin/categories', $limitedJar, null, false);
    $location = '';
    if (preg_match('/^Location:\s*(.+)$/mi', $res['headers'], $match) === 1)
        $location = trim($match[1]);
    check(
        in_array($res['status'], [301, 302, 303, 307, 308], true) && str_ends_with(rtrim($location, '/'), '/admin'),
        $driver . ' security: limited admin is redirected away from category management' . ($location === '' || !str_ends_with(rtrim($location, '/'), '/admin') ? ' (status=' . $res['status'] . ', location=' . $location . ')' : '')
    );

    $res = curlRequest('POST', $baseUrl . 'admin/categories', $limitedJar, [
        'csrf_token' => $limitedCsrf,
        'action' => 'create',
        'category_name' => 'Unauthorized category',
        'category_desc' => 'Should not be created',
        'category_icon' => 'folder',
        'category_position' => '9',
    ], false);
    $categoryCountAfter = (int) ($securityDb->Query('SELECT COUNT(*) AS total FROM bit_categories')->FetchArray()['total'] ?? 0);
    check($categoryCountAfter === $categoryCountBefore, $driver . ' security: blocked category POST does not create a category');

    // Admin section POST handling still works after the refactor.
    $res = curlRequest('POST', $baseUrl . 'admin/categories', $jar, [
        'csrf_token' => $apiCsrf,
        'action' => 'create',
        'category_name' => 'Admin section test',
        'category_desc' => 'Created by installer flow',
        'category_icon' => 'folder',
        'category_position' => '90',
    ], false);
    check(in_array($res['status'], [302, 303], true), $driver . ' admin: category create redirects');
    $createdCategory = $securityDb->Query('SELECT id FROM bit_categories WHERE category_name = ? LIMIT 1', 'Admin section test')->FetchArray();
    check(!empty($createdCategory), $driver . ' admin: category create stores the category');

    if (!empty($createdCategory))
    {
        $res = curlRequest('POST', $baseUrl . 'admin/categories', $jar, [
            'csrf_token' => $apiCsrf,
            'action' => 'delete',
            'category_id' => (int) $createdCategory['id'],
        ], false);
        check(in_array($res['status'], [302, 303], true), $driver . ' admin: category delete redirects');
        $deletedCategory = $securityDb->Query('SELECT id FROM bit_categories WHERE id = ? LIMIT 1', (int) $createdCategory['id'])->FetchArray();
        check(empty($deletedCategory), $driver . ' admin: category delete removes the category');
    }


    // Attachment edge cases through HTTP: AJAX reply, fast reply, edit, invalid type, oversize.
    $edgeForumRow = $securityDb->Query('SELECT id FROM bit_forums ORDER BY id ASC LIMIT 1')->FetchArray();
    $edgeForumID = (int) ($edgeForumRow['id'] ?? 0);
    $edgeThreadID = App\Forum\Controllers\ThreadController::Create(
        $securityDb,
        $adminID,
        'Attachment edge coverage thread',
        '<p>Attachment edge coverage.</p>',
        false,
        false,
        0,
        $edgeForumID
    );
    check($edgeThreadID > 0, $driver . ' attachments: edge coverage thread is created');

    $edgeTxt = $work . DIRECTORY_SEPARATOR . 'edge-note.txt';
    $edgeLarge = $work . DIRECTORY_SEPARATOR . 'edge-large.txt';
    $edgeBad = $work . DIRECTORY_SEPARATOR . 'edge-bad.php';
    file_put_contents($edgeTxt, "Inline edge attachment.\n");
    file_put_contents($edgeLarge, str_repeat('A', 2048));
    file_put_contents($edgeBad, '<?php echo "bad";');

    $res = curlRequest('POST', $baseUrl . 'post', $jar, [
        'csrf_token' => $apiCsrf,
        'thread' => $edgeThreadID,
        'page' => 1,
        'content' => 'AJAX reply inline {{attachment:1}} check.',
        'attachments[0]' => new CURLFile($edgeTxt, 'text/plain', 'edge-note.txt'),
    ], false, ['X-Requested-With: XMLHttpRequest', 'Accept: application/json']);
    $edgeReplyPayload = json_decode($res['body'], true);
    $edgeReplyID = (int) ($edgeReplyPayload['post_id'] ?? 0);
    check(
        $res['status'] === 200 && $edgeReplyID > 0 && !empty($edgeReplyPayload['post_url']),
        $driver . ' attachments: AJAX reply with upload returns JSON post URL'
    );
    $edgeReplyRow = $edgeReplyID > 0
        ? $securityDb->Query('SELECT post_content FROM bit_posts WHERE id = ?', $edgeReplyID)->FetchArray()
        : [];
    check(
        str_contains((string) ($edgeReplyRow['post_content'] ?? ''), '/attachment/')
            && str_contains((string) ($edgeReplyRow['post_content'] ?? ''), 'edge-note.txt')
            && !str_contains((string) ($edgeReplyRow['post_content'] ?? ''), '{{attachment:'),
        $driver . ' attachments: AJAX reply stores inline attachment markup'
    );

    $res = curlRequest('POST', $baseUrl . 'post', $jar, [
        'csrf_token' => $apiCsrf,
        'ajax' => '1',
        'thread' => $edgeThreadID,
        'page' => 1,
        'content' => 'Fast reply upload {{attachment:1}} check.',
        'attachments[0]' => new CURLFile($edgeTxt, 'text/plain', 'fast-note.txt'),
    ], false);
    $fastReplyPayload = json_decode($res['body'], true);
    $fastReplyID = (int) ($fastReplyPayload['post_id'] ?? 0);
    $fastReplyRow = $fastReplyID > 0
        ? $securityDb->Query('SELECT post_content FROM bit_posts WHERE id = ?', $fastReplyID)->FetchArray()
        : [];
    check(
        $res['status'] === 200 && $fastReplyID > 0
            && str_contains((string) ($fastReplyRow['post_content'] ?? ''), 'fast-note.txt')
            && str_contains((string) ($fastReplyRow['post_content'] ?? ''), '/attachment/')
            && !str_contains((string) ($fastReplyRow['post_content'] ?? ''), '{{attachment:'),
        $driver . ' attachments: fast-reply multipart upload resolves inline tokens'
    );

    $res = curlRequest('POST', $baseUrl . 'edit', $jar, [
        'csrf_token' => $apiCsrf,
        'type' => 'post',
        'id' => $edgeReplyID,
        'action' => 'save',
        'content' => 'Edited inline {{attachment:1}} replacement.',
        'attachments[0]' => new CURLFile($edgeTxt, 'text/plain', 'edited-note.txt'),
    ], false, ['X-Requested-With: XMLHttpRequest', 'Accept: application/json']);
    $editPayload = json_decode($res['body'], true);
    $editedRow = $edgeReplyID > 0
        ? $securityDb->Query('SELECT post_content FROM bit_posts WHERE id = ?', $edgeReplyID)->FetchArray()
        : [];
    check(
        $res['status'] === 200 && !empty($editPayload['ok'])
            && str_contains((string) ($editPayload['content_html'] ?? ''), 'edited-note.txt')
            && str_contains((string) ($editPayload['content_html'] ?? ''), '/attachment/')
            && !str_contains((string) ($editPayload['content_html'] ?? ''), '{{attachment:')
            && str_contains((string) ($editedRow['post_content'] ?? ''), 'edited-note.txt')
            && !str_contains((string) ($editedRow['post_content'] ?? ''), '{{attachment:'),
        $driver . ' attachments: edit-page AJAX update resolves inline replacement'
    );

    if (!empty($editPayload['redirect']))
    {
        $res = curlRequest('GET', (string) $editPayload['redirect'], $jar);
        $hasErrors = preg_match('/(Fatal error|Uncaught|Parse error|PHP Warning|PHP Notice|PHP Deprecated)/i', $res['body']) === 1;
        check(
            $res['status'] === 200 && !$hasErrors
                && str_contains($res['body'], 'Edited inline')
                && str_contains($res['body'], 'edited-note.txt')
                && !str_contains($res['body'], '{{attachment:'),
            $driver . ' attachments: edited inline attachment renders on the thread page'
        );
    }

    $postsBeforeReject = (int) ($securityDb->Query('SELECT COUNT(*) AS total FROM bit_posts')->FetchArray()['total'] ?? 0);
    $filesBeforeReject = (int) ($securityDb->Query('SELECT COUNT(*) AS total FROM bit_attachments')->FetchArray()['total'] ?? 0);
    $res = curlRequest('POST', $baseUrl . 'post', $jar, [
        'csrf_token' => $apiCsrf,
        'thread' => $edgeThreadID,
        'page' => 1,
        'content' => 'Should reject invalid attachment type.',
        'attachments[0]' => new CURLFile($edgeBad, 'application/x-httpd-php', 'edge-bad.php'),
    ], false, ['X-Requested-With: XMLHttpRequest', 'Accept: application/json']);
    $badPayload = json_decode($res['body'], true);
    check(
        $res['status'] === 422 && is_array($badPayload)
            && str_contains(strtolower((string) ($badPayload['error'] ?? '')), 'not allowed'),
        $driver . ' attachments: unsupported upload type is rejected through HTTP'
    );
    check(
        (int) ($securityDb->Query('SELECT COUNT(*) AS total FROM bit_posts')->FetchArray()['total'] ?? 0) === $postsBeforeReject
            && (int) ($securityDb->Query('SELECT COUNT(*) AS total FROM bit_attachments')->FetchArray()['total'] ?? 0) === $filesBeforeReject,
        $driver . ' attachments: rejected upload type creates no post or file record'
    );

    $attachmentMaxRow = $securityDb->Query("SELECT attachment_max_size FROM bit_settings WHERE settings_key = 'core'")->FetchArray();
    $originalAttachmentMax = (int) ($attachmentMaxRow['attachment_max_size'] ?? 5120);
    $securityDb->Query("UPDATE bit_settings SET attachment_max_size = ? WHERE settings_key = 'core'", 1);
    $res = curlRequest('POST', $baseUrl . 'post', $jar, [
        'csrf_token' => $apiCsrf,
        'thread' => $edgeThreadID,
        'page' => 1,
        'content' => 'Should reject oversized attachment.',
        'attachments[0]' => new CURLFile($edgeLarge, 'text/plain', 'edge-large.txt'),
    ], false, ['X-Requested-With: XMLHttpRequest', 'Accept: application/json']);
    $securityDb->Query("UPDATE bit_settings SET attachment_max_size = ? WHERE settings_key = 'core'", $originalAttachmentMax);
    $oversizePayload = json_decode($res['body'], true);
    check(
        $res['status'] === 422 && is_array($oversizePayload)
            && str_contains((string) ($oversizePayload['error'] ?? ''), '1 KB'),
        $driver . ' attachments: oversized upload is rejected through HTTP'
    );
    check(
        (int) ($securityDb->Query('SELECT COUNT(*) AS total FROM bit_posts')->FetchArray()['total'] ?? 0) === $postsBeforeReject
            && (int) ($securityDb->Query('SELECT COUNT(*) AS total FROM bit_attachments')->FetchArray()['total'] ?? 0) === $filesBeforeReject,
        $driver . ' attachments: rejected oversized upload creates no post or file record'
    );

    @unlink($edgeTxt);
    @unlink($edgeLarge);
    @unlink($edgeBad);

    // Security: account settings require the current password and revoke other sessions.
    $limitedJar2 = $work . DIRECTORY_SEPARATOR . 'limited-cookies-2.txt';
    $res = curlRequest('GET', $baseUrl . 'login', $limitedJar2);
    $secondCsrf = extractCsrf($res['body']);
    $res = curlRequest('POST', $baseUrl . 'login/process', $limitedJar2, [
        'username' => 'limitedadmin',
        'password' => 'LimitedPass1!',
        'csrf_token' => $secondCsrf,
    ], false);
    check(in_array($res['status'], [302, 303], true), $driver . ' security: second session signs in');

    $res = curlRequest('GET', $baseUrl . 'settings', $limitedJar);
    $settingsCsrf = extractCsrf($res['body']);
    check(
        $res['status'] === 200 && $settingsCsrf !== ''
            && str_contains($res['body'], 'name="current_password"')
            && preg_match('/<form[^>]*action="[^"]*logout"[^>]*method="post"/i', $res['body']) === 1,
        $driver . ' security: settings renders current-password field and POST logout forms'
    );

    $settingsBase = [
        'csrf_token' => $settingsCsrf,
        'email' => 'limited@example.test',
        'bio' => '',
        'signature' => '',
        'locale' => '',
        'timezone' => '',
        'notify_replies' => '1',
        'notify_mentions' => '1',
        'notify_reactions' => '1',
    ];

    $res = curlRequest('POST', $baseUrl . 'settings', $limitedJar, $settingsBase + [
        'password' => 'NewLimitedPass1!',
        'password_confirm' => 'NewLimitedPass1!',
    ], false);
    $accountRow = $securityDb->Query('SELECT pass FROM bit_accounts WHERE id = ? LIMIT 1', $limitedUserID)->FetchArray();
    check(
        in_array($res['status'], [302, 303], true)
            && App\Classes\PasswordUtils::Verify('LimitedPass1!', (string) ($accountRow['pass'] ?? ''))
            && !App\Classes\PasswordUtils::Verify('NewLimitedPass1!', (string) ($accountRow['pass'] ?? '')),
        $driver . ' security: password change without current password is rejected'
    );

    $res = curlRequest('POST', $baseUrl . 'settings', $limitedJar, $settingsBase + [
        'current_password' => 'WrongPass1!',
        'password' => 'NewLimitedPass1!',
        'password_confirm' => 'NewLimitedPass1!',
    ], false);
    $accountRow = $securityDb->Query('SELECT pass FROM bit_accounts WHERE id = ? LIMIT 1', $limitedUserID)->FetchArray();
    check(
        in_array($res['status'], [302, 303], true)
            && App\Classes\PasswordUtils::Verify('LimitedPass1!', (string) ($accountRow['pass'] ?? '')),
        $driver . ' security: password change with wrong current password is rejected'
    );

    $res = curlRequest('POST', $baseUrl . 'settings', $limitedJar, [
        'email' => 'limited-updated@example.test',
    ] + $settingsBase, false);
    $accountRow = $securityDb->Query('SELECT email FROM bit_accounts WHERE id = ? LIMIT 1', $limitedUserID)->FetchArray();
    check(
        in_array($res['status'], [302, 303], true)
            && ($accountRow['email'] ?? '') === 'limited@example.test',
        $driver . ' security: email change without current password is rejected'
    );

    $resetToken = App\Forum\Controllers\MailController::IssueToken(
        $securityDb,
        $limitedUserID,
        App\Forum\Controllers\MailController::PURPOSE_RESET,
        3600
    );
    check($resetToken !== '', $driver . ' security: reset token is issued before password change');

    $res = curlRequest('POST', $baseUrl . 'settings', $limitedJar, $settingsBase + [
        'current_password' => 'LimitedPass1!',
        'password' => 'NewLimitedPass1!',
        'password_confirm' => 'NewLimitedPass1!',
    ], false);
    $accountRow = $securityDb->Query('SELECT pass FROM bit_accounts WHERE id = ? LIMIT 1', $limitedUserID)->FetchArray();
    $tokenCount = (int) ($securityDb->Query('SELECT COUNT(*) AS total FROM bit_account_tokens WHERE user_id = ?', $limitedUserID)->FetchArray()['total'] ?? 0);
    check(
        in_array($res['status'], [302, 303], true)
            && App\Classes\PasswordUtils::Verify('NewLimitedPass1!', (string) ($accountRow['pass'] ?? ''))
            && $tokenCount === 0,
        $driver . ' security: password change requires the current password and clears reset tokens'
    );

    $res = curlRequest('GET', $baseUrl . 'settings', $limitedJar2, null, false);
    $location = '';
    if (preg_match('/^Location:\s*(.+)$/mi', $res['headers'], $match) === 1)
        $location = trim($match[1]);
    check(
        in_array($res['status'], [302, 303], true) && str_ends_with(rtrim($location, '/'), '/login'),
        $driver . ' security: password change invalidates other active sessions'
    );

    $res = curlRequest('GET', $baseUrl . 'settings', $limitedJar);
    $settingsCsrf = extractCsrf($res['body']);
    check(
        $res['status'] === 200 && str_contains($res['body'], 'limitedadmin'),
        $driver . ' security: password change keeps the current session signed in'
    );

    $res = curlRequest('GET', $baseUrl . 'logout', $limitedJar, null, false);
    check(in_array($res['status'], [302, 303], true), $driver . ' security: GET logout redirects');
    $res = curlRequest('GET', $baseUrl . 'settings', $limitedJar);
    $settingsCsrf = extractCsrf($res['body']);
    check(
        $res['status'] === 200 && $settingsCsrf !== '',
        $driver . ' security: GET logout does not sign the member out'
    );

    $res = curlRequest('POST', $baseUrl . 'logout', $limitedJar, ['csrf_token' => 'invalid'], false);
    check(in_array($res['status'], [302, 303], true), $driver . ' security: POST logout with invalid CSRF redirects');
    $res = curlRequest('GET', $baseUrl . 'settings', $limitedJar);
    $settingsCsrf = extractCsrf($res['body']);
    check(
        $res['status'] === 200 && $settingsCsrf !== '',
        $driver . ' security: POST logout without valid CSRF does not sign the member out'
    );

    $res = curlRequest('POST', $baseUrl . 'logout', $limitedJar, ['csrf_token' => $settingsCsrf], false);
    check(in_array($res['status'], [302, 303], true), $driver . ' security: POST logout with CSRF redirects');
    $res = curlRequest('GET', $baseUrl . 'settings', $limitedJar, null, false);
    $location = '';
    if (preg_match('/^Location:\s*(.+)$/mi', $res['headers'], $match) === 1)
        $location = trim($match[1]);
    check(
        in_array($res['status'], [302, 303], true) && str_ends_with(rtrim($location, '/'), '/login'),
        $driver . ' security: POST logout with CSRF ends the session'
    );

    $res = curlRequest('GET', $baseUrl . 'login', $limitedJar);
    $loginCsrf = extractCsrf($res['body']);
    $res = curlRequest('POST', $baseUrl . 'login/process', $limitedJar, [
        'username' => 'limitedadmin',
        'password' => 'NewLimitedPass1!',
        'csrf_token' => $loginCsrf,
    ], false);
    $location = '';
    if (preg_match('/^Location:\s*(.+)$/mi', $res['headers'], $match) === 1)
        $location = trim($match[1]);
    check(
        in_array($res['status'], [302, 303], true) && !str_ends_with(rtrim($location, '/'), '/login'),
        $driver . ' security: new password signs in after logout'
    );

    $res = curlRequest('GET', $baseUrl . 'settings', $limitedJar);
    $settingsCsrf = extractCsrf($res['body']);
    $res = curlRequest('POST', $baseUrl . 'settings', $limitedJar, [
        'csrf_token' => $settingsCsrf,
        'email' => 'limited-new@example.test',
        'bio' => '',
        'signature' => '',
        'current_password' => 'NewLimitedPass1!',
        'locale' => '',
        'timezone' => '',
        'notify_replies' => '1',
        'notify_mentions' => '1',
        'notify_reactions' => '1',
    ], false);
    $accountRow = $securityDb->Query('SELECT email, email_verified_at FROM bit_accounts WHERE id = ? LIMIT 1', $limitedUserID)->FetchArray();
    check(
        in_array($res['status'], [302, 303], true)
            && ($accountRow['email'] ?? '') === 'limited-new@example.test'
            && empty($accountRow['email_verified_at']),
        $driver . ' security: email change with current password updates email and requires reactivation'
    );

    // SMTP: settings validation, password handling, test message, and password reset.
    $smtpFile = $copy . '/app/storage/mail/smtp.json';
    $smtpPort = $work . DIRECTORY_SEPARATOR . 'smtp-port';
    $smtpLog = $work . DIRECTORY_SEPARATOR . 'smtp-log';
    @unlink($smtpPort);
    @unlink($smtpLog);
    $smtpProc = proc_open(
        [PHP_BINARY, __DIR__ . '/smtp_server.php', $smtpPort, $smtpLog, 'plain'],
        [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']],
        $smtpPipes
    );
    for ($i = 0; $i < 100 && !is_file($smtpPort); $i++)
        usleep(50000);

    $smtp = [
        'mail_transport' => 'smtp',
        'mail_from_name' => 'Forum',
        'mail_from_email' => 'forum@example.test',
        'smtp_host' => '127.0.0.1',
        'smtp_port' => trim((string) file_get_contents($smtpPort)),
        'smtp_encryption' => 'none',
        'smtp_username' => 'mailer',
        'smtp_password' => '',
    ];
    $saveMail = static fn (array $changes = []): array => curlJson($baseUrl . 'api/mail', $jar, $changes + $smtp, $apiCsrf);

    check($saveMail()['status'] === 400, $driver . ' smtp: a username without a password is rejected');
    check($saveMail(['smtp_password' => 'x', 'smtp_host' => ''])['status'] === 400, $driver . ' smtp: the server is required');
    check($saveMail(['smtp_password' => 'x', 'smtp_port' => '70000'])['status'] === 400, $driver . ' smtp: an invalid port is rejected');
    check($saveMail(['smtp_password' => 'x', 'mail_from_email' => ''])['status'] === 400, $driver . ' smtp: the From address is required');
    check(!is_file($smtpFile), $driver . ' smtp: rejected settings do not store a password');
    check($saveMail(['smtp_password' => 'SmtpSecret-1'])['status'] === 200, $driver . ' smtp: valid settings are saved');
    check(is_file($smtpFile) && (DIRECTORY_SEPARATOR === '\\' || (fileperms($smtpFile) & 0777) === 0600), $driver . ' smtp: the password file is private');
    $settingsRow = $securityDb->Query('SELECT * FROM bit_settings')->FetchArray();
    check(!in_array('SmtpSecret-1', $settingsRow, true), $driver . ' smtp: the password is not in the database');
    $res = curlRequest('GET', $baseUrl . 'admin/settings/mail', $jar);
    check(
        $res['status'] === 200 && str_contains($res['body'], 'A password is saved.')
            && !str_contains($res['body'], 'SmtpSecret-1') && preg_match('/\\{(t:|smtp_)/', $res['body']) === 0,
        $driver . ' smtp: the admin page never shows the password'
    );
    check($saveMail()['status'] === 200 && str_contains((string) file_get_contents($smtpFile), 'SmtpSecret-1'), $driver . ' smtp: an empty password keeps the saved one');
    $res = $saveMail(['smtp_host' => 'other.example.test']);
    check($res['status'] === 400 && str_contains($res['body'], 'password again'), $driver . ' smtp: a new server needs the password again');

    $res = curlJson($baseUrl . 'api/mail/test', $jar, [], 'invalid');
    check($res['status'] === 403, $driver . ' smtp: the test message requires a CSRF token');
    $res = curlJson($baseUrl . 'api/mail/test', $jar, [], $apiCsrf);
    $smtpSent = (string) @file_get_contents($smtpLog);
    check($res['status'] === 200 && str_contains($smtpSent, 'RCPT TO:<installadmin@example.test>'), $driver . ' smtp: the test message reaches the administrator');
    check(str_contains($smtpSent, base64_encode("\0mailer\0SmtpSecret-1")), $driver . ' smtp: the saved password is used');

    $securityDb->Query('DELETE FROM bit_account_tokens');
    $smtpJar = $work . DIRECTORY_SEPARATOR . 'smtp-cookies.txt';
    $res = curlRequest('GET', $baseUrl . 'forgot', $smtpJar);
    curlRequest('POST', $baseUrl . 'forgot', $smtpJar, ['csrf_token' => extractCsrf($res['body']), 'email' => 'installadmin@example.test'], false);
    for ($i = 0; $i < 60 && substr_count((string) @file_get_contents($smtpLog), 'RCPT TO') < 2; $i++)
        usleep(50000);
    check(substr_count((string) @file_get_contents($smtpLog), 'RCPT TO:<installadmin@example.test>') === 2, $driver . ' smtp: password reset is sent after the response');
    @unlink($smtpJar);

    proc_terminate($smtpProc);
    proc_close($smtpProc);
    $res = curlJson($baseUrl . 'api/mail/test', $jar, [], $apiCsrf);
    check($res['status'] === 400 && str_contains($res['body'], 'Could not communicate') && !str_contains($res['body'], 'SmtpSecret-1'), $driver . ' smtp: an unavailable server is explained');
    check($saveMail(['mail_transport' => 'log', 'smtp_username' => ''])['status'] === 200 && !is_file($smtpFile), $driver . ' smtp: removing the username removes the password');
    $securityDb->Query('DELETE FROM bit_account_tokens');
    $securityDb->Query('DELETE FROM bit_password_reset_attempts');

    // Email activation: required by default, optional, and possible by hand.
    $regSettings = [
        'registration_terms' => 'Follow the forum rules.',
        'registration_enabled' => 'on',
        'registration_closed_message' => '',
        'registration_min_delay' => '0',
        'registration_ip_limit' => '100',
        'registration_email_mode' => 'off',
        'registration_email_domains' => '',
    ];
    $saveRegistration = static fn (array $changes = []): array => curlJson($baseUrl . 'api/registration', $jar, $changes + $regSettings, $apiCsrf);
    $regJar = $work . DIRECTORY_SEPARATOR . 'registration-cookies.txt';
    $register = static function (string $name) use ($baseUrl, $regJar, $securityDb): array {
        @unlink($regJar);
        $res = curlRequest('GET', $baseUrl . 'register', $regJar);
        preg_match('/name="form_nonce" value="([^"]+)"/', $res['body'], $nonce);
        curlRequest('POST', $baseUrl . 'register', $regJar, [
            'csrf_token' => extractCsrf($res['body']),
            'form_nonce' => $nonce[1] ?? '',
            'username' => $name,
            'email' => $name . '@example.test',
            'password' => 'Activation-Pass-1',
            'password_confirm' => 'Activation-Pass-1',
            'terms' => '1',
        ], false);
        return $securityDb->Query('SELECT id, email_verified_at FROM bit_accounts WHERE username = ?', $name)->FetchArray();
    };
    $signIn = static function (string $name) use ($baseUrl, $regJar): bool {
        @unlink($regJar);
        $res = curlRequest('GET', $baseUrl . 'login', $regJar);
        curlRequest('POST', $baseUrl . 'login', $regJar, ['csrf_token' => extractCsrf($res['body']), 'username' => $name, 'password' => 'Activation-Pass-1'], false);
        return curlRequest('GET', $baseUrl . 'settings', $regJar, [], false)['status'] === 200;
    };

    check($saveRegistration(['registration_email_activation' => 'on'])['status'] === 200, $driver . ' activation: settings are saved');
    $pending = $register('pendingone');
    check(!empty($pending) && empty($pending['email_verified_at']) && !$signIn('pendingone'), $driver . ' activation: a new member must activate first');
    $res = curlRequest('GET', $baseUrl . 'admin/users', $jar);
    $activateForm = 'activate-user-' . (int) $pending['id'];
    check(str_contains($res['body'], 'id="' . $activateForm . '"') && str_contains($res['body'], 'Not activated'), $driver . ' activation: the user list offers manual activation');
    $activatePost = ['action' => 'activate', 'user_id' => (string) $pending['id']];
    curlRequest('POST', $baseUrl . 'admin/users', $jar, $activatePost + ['csrf_token' => 'invalid'], false);
    check(!$signIn('pendingone'), $driver . ' activation: manual activation requires a CSRF token');
    curlRequest('POST', $baseUrl . 'admin/users', $jar, $activatePost + ['csrf_token' => extractCsrf($res['body'])], false);
    check($signIn('pendingone'), $driver . ' activation: a manually activated member can sign in');
    check((int) $securityDb->Query("SELECT COUNT(*) AS total FROM bit_audit_log WHERE action = 'user.activate'")->FetchArray()['total'] === 1, $driver . ' activation: manual activation is in the audit log');
    $res = curlRequest('GET', $baseUrl . 'admin/users', $jar);
    check(!str_contains($res['body'], $activateForm), $driver . ' activation: active members have no activation button');

    $waiting = $register('pendingtwo');
    check($saveRegistration()['status'] === 200, $driver . ' activation: the requirement can be turned off');
    $res = curlRequest('GET', $baseUrl . 'admin/settings/registration', $jar);
    check(preg_match('/name="registration_email_activation"[^>]*checked/', $res['body']) === 0 && !str_contains($res['body'], '{registration_'), $driver . ' activation: the settings page shows it as off');
    check(empty($waiting['email_verified_at']) && $signIn('pendingtwo'), $driver . ' activation: waiting members can sign in once it is off');
    $direct = $register('directone');
    check(!empty($direct['email_verified_at']) && $signIn('directone'), $driver . ' activation: new members can sign in right away when it is off');
    $res = curlRequest('GET', $baseUrl . 'settings', $regJar);
    curlRequest('POST', $baseUrl . 'settings', $regJar, [
        'csrf_token' => extractCsrf($res['body']),
        'email' => 'directone-new@example.test',
        'bio' => '',
        'signature' => '',
        'current_password' => 'Activation-Pass-1',
        'locale' => '',
        'timezone' => '',
    ], false);
    $direct = $securityDb->Query("SELECT email, email_verified_at FROM bit_accounts WHERE username = 'directone'")->FetchArray();
    check(
        $direct['email'] === 'directone-new@example.test' && !empty($direct['email_verified_at'])
            && curlRequest('GET', $baseUrl . 'settings', $regJar, [], false)['status'] === 200,
        $driver . ' activation: changing the email address keeps the member signed in when it is off'
    );
    check($saveRegistration(['registration_email_activation' => 'on'])['status'] === 200 && $signIn('directone'), $driver . ' activation: turning it back on keeps active members');
    @unlink($regJar);
    $securityDb->Query('DELETE FROM bit_account_tokens');
    $securityDb->Query('DELETE FROM bit_registration_attempts');

    // Logo and banner: uploads replace the theme images, a reset brings them back.
    $brandingUrl = $baseUrl . 'admin/settings/branding';
    $brandingDir = $copy . '/assets/images/branding/';
    // The copied project may bring images uploaded to the local forum.
    array_map('unlink', glob($brandingDir . '*.*') ?: []);
    $brandingFiles = static fn (): array => array_map('basename', glob($brandingDir . '*.*') ?: []);
    $sendBranding = static function (array $fields) use ($brandingUrl, $jar): array {
        $page = curlRequest('GET', $brandingUrl, $jar);
        return curlRequest('POST', $brandingUrl, $jar, $fields + ['csrf_token' => extractCsrf($page['body']), 'branding_action' => 'upload'], false);
    };
    $brandingRow = static fn (): array => $securityDb->Query('SELECT forum_logo, forum_banner FROM bit_settings')->FetchArray();
    $logoSource = $copy . '/themes/default/images/bb.webp';
    $res = $sendBranding(['image' => 'logo', 'branding_file' => new CURLFile($logoSource, 'image/webp', 'my-logo.php')]);
    $firstLogo = $brandingRow()['forum_logo'];
    check($res['status'] === 302 && preg_match('/^logo-[a-f0-9]{16}\.webp$/', $firstLogo) === 1 && $brandingFiles() === [$firstLogo], $driver . ' branding: logo is stored under a generated name');
    $sendBranding(['image' => 'banner', 'branding_file' => new CURLFile($logoSource, 'image/webp', 'banner.webp')]);
    $home = curlRequest('GET', $baseUrl, $jar)['body'];
    check(
        preg_match('/<img src="[^"]*' . preg_quote($firstLogo, '/') . '"/', $home) === 1
            && preg_match('/og:image" content="[^"]*' . preg_quote($firstLogo, '/') . '"/', $home) === 1
            && preg_match('/id="bg" style="[^"]*' . preg_quote($brandingRow()['forum_banner'], '/') . '/', $home) === 1,
        $driver . ' branding: header and link preview use the uploaded images'
    );
    $sendBranding(['image' => 'logo', 'branding_file' => new CURLFile($logoSource, 'image/webp', 'logo.webp')]);
    check($brandingRow()['forum_logo'] !== $firstLogo && !in_array($firstLogo, $brandingFiles(), true) && count($brandingFiles()) === 2, $driver . ' branding: a new logo removes the previous file');
    $beforeBranding = $brandingRow();
    $fakeLogo = $copy . '/fake-logo.png';
    file_put_contents($fakeLogo, '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>');
    $sendBranding(['image' => 'logo', 'branding_file' => new CURLFile($fakeLogo, 'image/png', 'logo.png')]);
    $sendBranding(['image' => 'logo']);
    $sendBranding(['image' => 'logo', 'branding_action' => 'reset', 'csrf_token' => 'wrong']);
    $guestJar = tempnam(sys_get_temp_dir(), 'bb_brand_');
    $guestPage = curlRequest('GET', $baseUrl . 'login', $guestJar);
    curlRequest('POST', $brandingUrl, $guestJar, ['csrf_token' => extractCsrf($guestPage['body']), 'image' => 'logo', 'branding_action' => 'reset']);
    @unlink($guestJar);
    check($brandingRow() === $beforeBranding && count($brandingFiles()) === 2, $driver . ' branding: other files, missing files, bad tokens, and guests change nothing');
    $sendBranding(['image' => 'logo', 'branding_action' => 'reset']);
    $sendBranding(['image' => 'banner', 'branding_action' => 'reset']);
    $home = curlRequest('GET', $baseUrl, $jar)['body'];
    check($brandingRow() === ['forum_logo' => '', 'forum_banner' => ''] && $brandingFiles() === [] && str_contains($home, 'themes/default/images/logo.webp') && str_contains($home, 'id="bg">'), $driver . ' branding: reset returns to the theme images');

    // Modes: the logo and banner can be turned off, and the banner can be a color; files stay.
    $modes = static fn (): array => array_values($securityDb->Query('SELECT forum_logo_mode, forum_banner_mode, forum_banner_color FROM bit_settings')->FetchArray());
    $sendBranding(['image' => 'logo', 'branding_file' => new CURLFile($logoSource, 'image/webp', 'logo.webp')]);
    $setMode = static fn (string $image, string $mode, string $color = '', array $more = []): array => $sendBranding($more + ['branding_action' => 'mode', 'image' => $image, 'mode' => $mode, 'color' => $color]);
    $setMode('banner', 'color', '#1D4ED8');
    $home = curlRequest('GET', $baseUrl, $jar)['body'];
    check($modes() === ['image', 'color', '#1d4ed8'] && str_contains($home, 'id="bg" style="background: #1d4ed8; opacity: 1"'), $driver . ' branding: the banner can be a color');
    foreach (['red', '#123456;}', ''] as $badColor)
        $setMode('banner', 'color', $badColor);
    $setMode('logo', 'color', '#123456');
    $setMode('banner', 'video');
    $setMode('banner', 'none', '', ['csrf_token' => 'wrong']);
    check($modes() === ['image', 'color', '#1d4ed8'], $driver . ' branding: invalid colors, modes, and bad tokens change nothing');
    $setMode('logo', 'none');
    $home = curlRequest('GET', $baseUrl, $jar)['body'];
    check(!str_contains($home, $brandingRow()['forum_logo']) && !str_contains($home, 'og:image"') && !str_contains($home, '<header class="is-bare">') && count($brandingFiles()) === 1, $driver . ' branding: the logo can be turned off without losing its file');
    $setMode('banner', 'none');
    $home = curlRequest('GET', $baseUrl, $jar)['body'];
    check(str_contains($home, '<header class="is-bare">') && str_contains($home, 'id="bg" style="background: none"'), $driver . ' branding: the header is bare with both turned off');
    $setMode('logo', 'image');
    check(str_contains(curlRequest('GET', $baseUrl, $jar)['body'], $brandingRow()['forum_logo']), $driver . ' branding: the uploaded logo comes back');
    $sendBranding(['image' => 'logo', 'branding_action' => 'reset']);
    $sendBranding(['image' => 'banner', 'branding_action' => 'reset']);
    $home = curlRequest('GET', $baseUrl, $jar)['body'];
    check(array_slice($modes(), 0, 2) === ['image', 'image'] && $brandingFiles() === [] && str_contains($home, 'id="bg">'), $driver . ' branding: reset also turns the images back on');

    // The footer logo works like the one in the header.
    $sendBranding(['image' => 'footer_logo', 'branding_file' => new CURLFile($logoSource, 'image/webp', 'footer.webp')]);
    $footerLogo = (string) $securityDb->Query('SELECT forum_footer_logo FROM bit_settings')->FetchArray()['forum_footer_logo'];
    $home = curlRequest('GET', $baseUrl, $jar)['body'];
    check(preg_match('/^footer_logo-[a-f0-9]{16}\.webp$/', $footerLogo) === 1 && preg_match('/class="footer-logo"[^>]*>\s*<img src="[^"]*' . preg_quote($footerLogo, '/') . '"/', $home) === 1 && str_contains($home, 'themes/default/images/logo.webp'), $driver . ' branding: the footer logo is replaced on its own');
    $setMode('footer_logo', 'none');
    check(!str_contains(curlRequest('GET', $baseUrl, $jar)['body'], 'class="footer-logo"') && $brandingFiles() === [$footerLogo], $driver . ' branding: the footer logo can be turned off');
    $sendBranding(['image' => 'footer_logo', 'branding_action' => 'reset']);
    check($brandingFiles() === [] && str_contains(curlRequest('GET', $baseUrl, $jar)['body'], 'themes/default/images/bb.webp'), $driver . ' branding: reset returns to the footer logo of the theme');

    // Accent color: a saved color or preset restyles every page, a reset returns to the theme.
    $accent = static fn (): string => (string) $securityDb->Query('SELECT forum_accent FROM bit_settings')->FetchArray()['forum_accent'];
    check(!str_contains($home, 'id="accent-color"'), $driver . ' accent: the theme colors are used by default');
    $res = $sendBranding(['branding_action' => 'accent', 'accent' => '#FACC15']);
    $home = curlRequest('GET', $baseUrl, $jar)['body'];
    check(
        $res['status'] === 302 && $accent() === '#facc15'
            && preg_match('/themes\/default\/styles\/global\.css.*<style id="accent-color">[^<]*--primary:#facc15;[^<]*--primary-inverse:#000000;/s', $home) === 1
            && str_contains(curlRequest('GET', $brandingUrl, $jar)['body'], '<style id="accent-color">'),
        $driver . ' accent: a saved color follows the theme styles in the forum and the panel'
    );
    foreach (['red', '#fff', '#12345g', '#123456;}</style><script>'] as $badColor)
        $sendBranding(['branding_action' => 'accent', 'accent' => $badColor]);
    $sendBranding(['branding_action' => 'accent_reset', 'csrf_token' => 'wrong']);
    check($accent() === '#facc15', $driver . ' accent: invalid colors and bad tokens change nothing');
    $page = curlRequest('GET', $brandingUrl, $jar);
    curlRequest('POST', $brandingUrl, $jar, ['csrf_token' => extractCsrf($page['body']), 'accent' => '#facc15', 'preset' => '#1d4ed8'], false);
    check($accent() === '#1d4ed8', $driver . ' accent: a preset is saved with one click');
    $sendBranding(['branding_action' => 'accent_reset']);
    check($accent() === '' && !str_contains(curlRequest('GET', $baseUrl, $jar)['body'], 'id="accent-color"'), $driver . ' accent: reset returns to the theme colors');

    // Flood control: members wait between posts, reports, and searches; staff do not.
    $res = curlJson($baseUrl . 'api/limits', $jar, ['flood_post_delay' => '600', 'flood_search_delay' => '600', 'flood_report_delay' => '5000'], $apiCsrf);
    check($res['status'] === 400, $driver . ' flood: settings API rejects an out-of-range delay');
    $res = curlJson($baseUrl . 'api/limits', $jar, ['flood_post_delay' => '600', 'flood_search_delay' => '45', 'flood_report_delay' => '45'], $apiCsrf);
    $floodSettings = $securityDb->Query('SELECT flood_post_delay, flood_search_delay, flood_report_delay FROM bit_settings')->FetchArray();
    check($res['status'] === 200 && array_map('intval', array_values($floodSettings)) === [600, 45, 45], $driver . ' flood: settings API saves the delays');
    $res = curlRequest('GET', $baseUrl . 'admin/settings/limits', $jar);
    check($res['status'] === 200 && str_contains($res['body'], 'name="flood_post_delay"') && str_contains($res['body'], 'value="600"'), $driver . ' flood: admin limits page shows the saved delays');

    $floodRankID = App\Forum\Controllers\RankController::GetIDByName($securityDb, 'User');
    App\Forum\Controllers\AccountController::Create($securityDb, 'floodmember', App\Classes\PasswordUtils::GetHash('FloodPass1!'), 'flood@example.test', $floodRankID);
    $floodUserID = (int) $securityDb->LastInsertID();
    $securityDb->Query('UPDATE bit_accounts SET email_verified_at = ? WHERE id = ?', App\Classes\Timezone::StorageNow(), $floodUserID);
    $floodForumID = (int) ($securityDb->Query('SELECT id FROM bit_forums WHERE is_locked = 0 ORDER BY id ASC LIMIT 1')->FetchArray()['id'] ?? 0);
    $floodThreads = [];
    foreach (['Flood thread one', 'Flood thread two'] as $floodTitle)
        $floodThreads[] = App\Forum\Controllers\ThreadController::Create($securityDb, $adminID, $floodTitle, '<p>Flood test</p>', false, false, 0, $floodForumID, -1);

    $floodJar = $work . DIRECTORY_SEPARATOR . 'flood-cookies.txt';
    $res = curlRequest('GET', $baseUrl . 'login', $floodJar);
    curlRequest('POST', $baseUrl . 'login/process', $floodJar, [
        'username' => 'floodmember',
        'password' => 'FloodPass1!',
        'csrf_token' => extractCsrf($res['body']),
    ], false);
    $res = curlRequest('GET', $baseUrl . 'post?thread=' . $floodThreads[0], $floodJar);
    $floodCsrf = extractCsrf($res['body']);
    $ajaxHeaders = ['X-Requested-With: XMLHttpRequest', 'Accept: application/json'];
    $reply = static fn(string $cookies, string $token, string $content, array $headers): array => curlRequest('POST', $baseUrl . 'post', $cookies, [
        'csrf_token' => $token,
        'thread' => $floodThreads[0],
        'content' => $content,
    ], false, $headers);

    $res = $reply($floodJar, $floodCsrf, '', $ajaxHeaders);
    check($res['status'] === 422, $driver . ' flood: an invalid reply is rejected by validation');
    $res = $reply($floodJar, $floodCsrf, 'First flood reply', $ajaxHeaders);
    check($res['status'] === 200, $driver . ' flood: an invalid reply does not delay the first valid one');
    $res = $reply($floodJar, $floodCsrf, 'Second flood reply', $ajaxHeaders);
    $floodError = (string) (json_decode($res['body'], true)['error'] ?? '');
    check($res['status'] === 429 && preg_match('/wait another (10|9) minutes/', $floodError) === 1 && stripos($res['headers'], 'Retry-After:') !== false, $driver . ' flood: a quick second reply returns the remaining time');
    $res = $reply($floodJar, $floodCsrf, 'Typed text to keep', []);
    check($res['status'] === 429 && str_contains($res['body'], 'You are posting too quickly') && str_contains($res['body'], 'Typed text to keep'), $driver . ' flood: the reply form keeps the typed text');
    $res = curlRequest('POST', $baseUrl . 'post', $floodJar, [
        'csrf_token' => $floodCsrf,
        'forum' => $floodForumID,
        'thread_title' => 'Too quick thread',
        'content' => 'Thread body',
    ], false, $ajaxHeaders);
    check($res['status'] === 429, $driver . ' flood: replies and new threads share one delay');
    $floodPosts = (int) ($securityDb->Query('SELECT COUNT(*) AS total FROM bit_posts WHERE user_id = ?', $floodUserID)->FetchArray()['total'] ?? 0);
    check($floodPosts === 1, $driver . ' flood: rejected replies are not stored');

    $staffStatuses = [];
    foreach (['Staff reply one', 'Staff reply two'] as $content)
        $staffStatuses[] = $reply($jar, $apiCsrf, $content, $ajaxHeaders)['status'];
    check($staffStatuses === [200, 200], $driver . ' flood: staff can post without waiting');

    $reports = [];
    foreach ($floodThreads as $floodThreadID)
        $reports[] = curlRequest('POST', $baseUrl . 'report', $floodJar, [
            'csrf_token' => $floodCsrf,
            'type' => 'thread',
            'id' => $floodThreadID,
            'reason' => 'spam',
            'details' => 'Report details to keep',
        ], false);
    check($reports[0]['status'] === 200 && $reports[1]['status'] === 429 && str_contains($reports[1]['body'], 'Report details to keep'), $driver . ' flood: a quick second report is delayed and keeps its details');

    $searches = [];
    foreach (['search/page/1?q=flood', 'search/page/1?q=other', 'search/page/1?q=flood'] as $searchPath)
        $searches[] = curlRequest('GET', $baseUrl . $searchPath, $floodJar);
    check(array_column($searches, 'status') === [200, 429, 200], $driver . ' flood: a new search is delayed but the current one can be reopened');
    check(str_contains($searches[1]['body'], 'You are searching too quickly'), $driver . ' flood: delayed search explains the wait');

    $guestJar = $work . DIRECTORY_SEPARATOR . 'flood-guest-cookies.txt';
    $guestFirst = curlRequest('GET', $baseUrl . 'search/page/1?q=flood', $guestJar);
    @unlink($guestJar);
    $guestSecond = curlRequest('GET', $baseUrl . 'search/page/1?q=other', $guestJar);
    check($guestFirst['status'] === 200 && $guestSecond['status'] === 429, $driver . ' flood: guests are limited by IP even without cookies');

    // IP and email bans: the admin list, registration, login, and the member ban form.
    $addressUrl = $baseUrl . 'admin/bans/addresses';
    $banAddress = static fn(string $address): array => curlRequest('POST', $addressUrl, $jar, [
        'csrf_token' => $apiCsrf, 'action' => 'ban', 'address' => $address, 'reason' => 'Address <b>reason</b>', 'duration' => '7',
    ], false);
    $loginAs = static function (string $username, string $password) use ($baseUrl, $work): string {
        $cookies = $work . DIRECTORY_SEPARATOR . 'address-cookies.txt';
        @unlink($cookies);
        $page = curlRequest('GET', $baseUrl . 'login', $cookies);
        curlRequest('POST', $baseUrl . 'login/process', $cookies, ['username' => $username, 'password' => $password, 'csrf_token' => extractCsrf($page['body'])], false);
        return curlRequest('GET', $baseUrl . 'login', $cookies)['body'];
    };

    $res = curlRequest('POST', $addressUrl, $jar, ['csrf_token' => 'wrong', 'action' => 'ban', 'address' => 'flood@example.test', 'reason' => 'No token', 'duration' => '7'], false);
    check(App\Forum\Controllers\AddressBanController::Count($securityDb, 'all') === 0, $driver . ' address bans: a wrong CSRF token is rejected');
    $res = curlRequest('GET', $addressUrl, $floodJar, null, false);
    check($res['status'] !== 200 || !str_contains($res['body'], 'name="address"'), $driver . ' address bans: members cannot open the list');
    $res = $banAddress('127.0.0.0/8');
    check($res['status'] === 200 && str_contains($res['body'], 'You cannot ban your own address') && str_contains($res['body'], 'value="127.0.0.0/8"'), $driver . ' address bans: own IP range is refused and the form keeps its values');
    $res = $banAddress('Flood@Example.test');
    check($res['status'] === 302, $driver . ' address bans: an email ban is stored');
    $res = $banAddress('flood@example.test');
    check(str_contains($res['body'], 'already has an active ban') && str_contains($res['body'], 'Address &lt;b&gt;reason&lt;/b&gt;') && !str_contains($res['body'], '<b>reason</b>'), $driver . ' address bans: duplicates are refused and the list is escaped');
    check(str_contains($loginAs('floodmember', 'FloodPass1!'), 'This email address is blocked'), $driver . ' address bans: a banned email cannot sign in');
    check(!str_contains($loginAs('floodmember', 'WrongPass1!'), 'This email address is blocked'), $driver . ' address bans: a wrong password does not reveal the ban');

    $emailBanID = (int) $securityDb->Query('SELECT MAX(id) AS id FROM bit_address_bans')->FetchArray()['id'];
    $res = curlRequest('POST', $addressUrl, $jar, ['csrf_token' => $apiCsrf, 'action' => 'lift', 'ban_id' => (string) $emailBanID], false);
    check($res['status'] === 302 && App\Forum\Controllers\AddressBanController::Count($securityDb, 'active') === 0, $driver . ' address bans: a ban can be lifted');
    $loginAs('floodmember', 'FloodPass1!');
    $lastIp = $securityDb->Query('SELECT last_ip FROM bit_accounts WHERE id = ?', $floodUserID)->FetchArray()['last_ip'];
    check($lastIp === '127.0.0.1', $driver . ' address bans: signing in works again and records the IP address');

    $ipBanID = App\Forum\Controllers\AddressBanController::Create($securityDb, App\Forum\Controllers\AddressBanController::Parse('127.0.0.1'), $adminID, 'Shared network', 0);
    check(str_contains($loginAs('floodmember', 'FloodPass1!'), 'Access from your network is blocked'), $driver . ' address bans: a banned IP address cannot sign in');
    $addressAudit = $securityDb->Query("SELECT COUNT(*) AS total FROM bit_audit_log WHERE action IN ('address.ban', 'address.unban')")->FetchArray();
    check((int) $addressAudit['total'] === 2, $driver . ' address bans: adding and lifting are audited');
    $securityDb->Query('DELETE FROM bit_address_bans WHERE id = ?', $ipBanID);

    $res = curlRequest('GET', $baseUrl . 'admin/users/page/1?q=floodmember', $jar);
    check(str_contains($res['body'], 'name="ban_email"') && str_contains($res['body'], 'name="ban_ip"'), $driver . ' address bans: the member ban form offers the email and last IP address');
    curlRequest('POST', $baseUrl . 'admin/users', $jar, [
        'csrf_token' => $apiCsrf, 'action' => 'ban', 'user_id' => (string) $floodUserID, 'reason' => 'Ban with email', 'duration' => '7', 'ban_email' => '1', 'ban_ip' => '1',
    ], false);
    $formBans = $securityDb->Query('SELECT ban_value FROM bit_address_bans WHERE lifted_at IS NULL')->FetchAll();
    check(array_column($formBans, 'ban_value') === ['flood@example.test'], $driver . ' address bans: the member ban form bans the email but not the own IP address');
    $securityDb->Query('DELETE FROM bit_address_bans');
    $securityDb->Query('DELETE FROM bit_user_bans WHERE user_id = ?', $floodUserID);
    @unlink($work . DIRECTORY_SEPARATOR . 'address-cookies.txt');

    // First-post approval: held posts stay private until staff decide.
    $floodRank = $securityDb->Query('SELECT * FROM bit_ranks WHERE id = ?', $floodRankID)->FetchArray();
    $saveApproval = static fn(string $count): array => curlRequest('POST', $baseUrl . 'admin/ranks', $jar, [
        'csrf_token' => $apiCsrf, 'action' => 'create', 'rank_name' => 'Approval ' . $count, 'rank_format' => '{username}', 'rank_position' => '1', 'rank_approval_posts' => $count,
    ], false);
    $saveApproval('101');
    $saveApproval('-1');
    $saveApproval('3');
    $approvalRanks = $securityDb->Query("SELECT rank_name, rank_approval_posts FROM bit_ranks WHERE rank_name LIKE 'Approval %'")->FetchAll();
    check(count($approvalRanks) === 1 && (int) $approvalRanks[0]['rank_approval_posts'] === 3, $driver . ' approval: the rank editor saves the count and checks its range');
    $securityDb->Query("DELETE FROM bit_ranks WHERE rank_name LIKE 'Approval %'");

    $securityDb->Query('UPDATE bit_settings SET flood_post_delay = 0');
    $securityDb->Query('DELETE FROM bit_posts WHERE user_id = ?', $floodUserID);
    $securityDb->Query('UPDATE bit_ranks SET rank_approval_posts = 5 WHERE id = ?', $floodRankID);
    $postsBefore = (int) $securityDb->Query('SELECT COUNT(*) AS total FROM bit_posts')->FetchArray()['total'];
    $heldTxt = $work . DIRECTORY_SEPARATOR . 'held-note.txt';
    file_put_contents($heldTxt, "Held attachment.\n");
    $res = curlRequest('POST', $baseUrl . 'post', $floodJar, [
        'csrf_token' => $floodCsrf, 'ajax' => '1', 'thread' => $floodThreads[0], 'page' => 1,
        'content' => 'Held <b>reply</b> {{attachment:1}}', 'attachments[0]' => new CURLFile($heldTxt, 'text/plain', 'held-note.txt'),
    ], false);
    $heldPayload = json_decode($res['body'], true);
    @unlink($heldTxt);
    $heldReply = $securityDb->Query('SELECT * FROM bit_pending_posts ORDER BY id DESC LIMIT 1')->FetchArray();
    $heldFile = $securityDb->Query('SELECT * FROM bit_attachments WHERE pending_id = ?', (int) ($heldReply['id'] ?? 0))->FetchArray();
    check(!empty($heldPayload['pending']) && !empty($heldReply) && !empty($heldFile)
        && (int) $securityDb->Query('SELECT COUNT(*) AS total FROM bit_posts')->FetchArray()['total'] === $postsBefore, $driver . ' approval: a new member\'s reply is held with its file');
    $fileUrl = $baseUrl . 'attachment/' . (int) ($heldFile['id'] ?? 0);
    $strangerJar = $work . DIRECTORY_SEPARATOR . 'stranger-cookies.txt';
    check(curlRequest('GET', $fileUrl, $strangerJar)['status'] === 404 && curlRequest('GET', $fileUrl, $floodJar)['status'] === 200 && curlRequest('GET', $fileUrl, $jar)['status'] === 200, $driver . ' approval: held files open only for the author and staff');
    @unlink($strangerJar);
    $res = curlRequest('POST', $baseUrl . 'post', $floodJar, ['csrf_token' => $floodCsrf, 'forum' => $floodForumID, 'thread_title' => 'Held new thread', 'content' => 'Held thread text'], false);
    $heldRedirect = $res['status'] === 302;
    $res = curlRequest('GET', $baseUrl . 'post?forum=' . $floodForumID . '&held=1', $floodJar);
    check($heldRedirect && $res['status'] === 200 && str_contains($res['body'], 'Waiting for approval') && empty($securityDb->Query("SELECT id FROM bit_threads WHERE thread_title = 'Held new thread'")->FetchArray()), $driver . ' approval: a new member\'s thread is held and the author is told');
    $heldThreadID = (int) $securityDb->Query("SELECT id FROM bit_pending_posts WHERE title = 'Held new thread'")->FetchArray()['id'];

    check(curlRequest('GET', $baseUrl . 'pending', $floodJar, null, false)['status'] === 403, $driver . ' approval: members cannot open the queue');
    $res = curlRequest('GET', $baseUrl . 'pending/page/1', $jar);
    check($res['status'] === 200 && str_contains($res['body'], 'Held new thread') && str_contains($res['body'], 'held-note.txt') && !str_contains($res['body'], '<b>reply</b>'), $driver . ' approval: staff see held posts with their files');
    check((int) $securityDb->Query("SELECT COUNT(*) AS total FROM bit_notifications WHERE type = 'post_pending' AND user_id = ?", $adminID)->FetchArray()['total'] === 1, $driver . ' approval: staff get one unread notice for several held posts');
    $decide = static fn(int $id, string $decision, string $token, string $reason = ''): array => curlRequest('POST', $baseUrl . 'pending/page/1', $jar, [
        'csrf_token' => $token, 'pending_id' => $id, 'decision' => $decision, 'reason' => $reason,
    ], false, $ajaxHeaders);
    check($decide((int) $heldReply['id'], 'approve', 'wrong')['status'] === 403 && App\Forum\Controllers\PendingPostController::Count($securityDb) === 2, $driver . ' approval: a wrong CSRF token is rejected');
    $res = $decide((int) $heldReply['id'], 'approve', $apiCsrf);
    $publishedReply = $securityDb->Query('SELECT * FROM bit_posts WHERE user_id = ? ORDER BY id DESC LIMIT 1', $floodUserID)->FetchArray();
    $publishedFile = $securityDb->Query('SELECT * FROM bit_attachments WHERE id = ?', (int) $heldFile['id'])->FetchArray();
    check($res['status'] === 200 && str_contains((string) ($publishedReply['post_content'] ?? ''), 'attachment/' . (int) $heldFile['id'])
        && (int) $publishedFile['pending_id'] === 0 && (int) $publishedFile['post_id'] === (int) $publishedReply['id'], $driver . ' approval: approving publishes the reply and its file');
    check($decide((int) $heldReply['id'], 'approve', $apiCsrf)['status'] === 409, $driver . ' approval: a handled post cannot be approved again');
    $res = $decide($heldThreadID, 'reject', $apiCsrf, 'Off topic');
    $authorNotices = $securityDb->Query("SELECT type, message FROM bit_notifications WHERE user_id = ? AND type IN ('post_approved', 'post_rejected') ORDER BY id", $floodUserID)->FetchAll();
    check($res['status'] === 200 && array_column($authorNotices, 'type') === ['post_approved', 'post_rejected'] && str_contains($authorNotices[1]['message'], 'Off topic'), $driver . ' approval: the author learns about both decisions and the reason');
    check((int) $securityDb->Query("SELECT COUNT(*) AS total FROM bit_audit_log WHERE action IN ('pending.approve', 'pending.reject')")->FetchArray()['total'] === 2, $driver . ' approval: decisions are audited');
    $securityDb->Query('UPDATE bit_ranks SET rank_approval_posts = ? WHERE id = ?', (int) $floodRank['rank_approval_posts'], $floodRankID);

    // Link posting permission: only new links to other sites are refused.
    $linkFlag = App\Classes\Permissions::POSTING_LINKS;
    $floodFlags = (int) $floodRank['rank_flags'];
    check(($floodFlags & $linkFlag) !== 0, $driver . ' links: the default member rank may post links');
    $reply = static fn(string $content): int => curlRequest('POST', $baseUrl . 'post', $floodJar, [
        'csrf_token' => $floodCsrf, 'ajax' => '1', 'thread' => $floodThreads[0], 'page' => 1, 'content' => $content,
    ], false)['status'];
    check(($reply('See [this](https://known.example/a?b=1&c=2)')) === 200, $driver . ' links: a rank with the permission posts links');
    $securityDb->Query('UPDATE bit_ranks SET rank_flags = ? WHERE id = ?', $floodFlags & ~$linkFlag, $floodRankID);
    $refused = true;
    foreach (['[x](https://spam.example)', '![x](http://spam.example/a.png)', '[x](//spam.example)', 'go to www.spam.example', 'ht**tps**://spam.example', '[x](https://known.example/other)'] as $content)
        $refused = $refused && $reply($content) === 422;
    check($refused, $driver . ' links: a rank without the permission cannot post links');
    check(($reply("> See [this](https://known.example/a?b=1&c=2)\n\nAgreed, [home](" . $baseUrl . ') and [search](/search)')) === 200, $driver . ' links: quoted links and links within the forum stay allowed');
    $linkPost = (int) $securityDb->Query('SELECT MAX(id) AS id FROM bit_posts WHERE user_id = ?', $floodUserID)->FetchArray()['id'];
    $securityDb->Query('UPDATE bit_ranks SET rank_flags = ? WHERE id = ?', ($floodFlags & ~$linkFlag) | App\Classes\Permissions::EDITING_POSTS, $floodRankID);
    $edit = static fn(string $content): ?array => json_decode(curlRequest('POST', $baseUrl . 'edit', $floodJar, [
        'csrf_token' => $floodCsrf, 'type' => 'post', 'id' => $linkPost, 'action' => 'save', 'content' => $content,
    ], false, ['X-Requested-With: XMLHttpRequest'])['body'], true);
    check(($edit('New [x](https://spam.example)')['ok'] ?? true) === false && ($edit('Kept [this](https://known.example/a?b=1&c=2)')['ok'] ?? false) === true, $driver . ' links: edits keep old links but cannot add new ones');
    $floodEmail = (string) $securityDb->Query('SELECT email FROM bit_accounts WHERE id = ?', $floodUserID)->FetchArray()['email'];
    curlRequest('POST', $baseUrl . 'settings', $floodJar, ['csrf_token' => $floodCsrf, 'email' => $floodEmail, 'bio' => 'Hi', 'signature' => 'https://spam.example'], false);
    $signature = $securityDb->Query('SELECT bio, signature FROM bit_accounts WHERE id = ?', $floodUserID)->FetchArray();
    check((string) $signature['bio'] === '' && (string) $signature['signature'] === '', $driver . ' links: the signature follows the same rule');
    $securityDb->Query('UPDATE bit_ranks SET rank_flags = ? WHERE id = ?', $floodFlags, $floodRankID);

    // Two-factor authentication: setup, second login step, rank requirement, staff reset.
    $setupUrl = $baseUrl . 'twofactor/setup';
    $post2fa = static fn(string $cookies, string $csrf, array $fields): array => curlRequest('POST', $setupUrl, $cookies, ['csrf_token' => $csrf] + $fields, false);
    $isOn = static fn(): bool => App\Forum\Controllers\TwoFactorController::IsEnabled($securityDb, $floodUserID);
    $location = static fn(array $res): string => preg_match('/^location:\s*(\S+)/mi', $res['headers'], $m) === 1 ? $m[1] : '';
    $res = curlRequest('GET', $setupUrl, $floodJar);
    preg_match('/secret=([A-Z2-7]+)/', $res['body'], $m);
    $secret2fa = $m[1] ?? '';
    check($res['status'] === 200 && $secret2fa !== '' && str_contains($res['body'], '<svg'), $driver . ' two-factor: the setup page shows the key and its QR code');
    $now = intdiv(time(), App\Classes\Totp::STEP);
    $setupCode = App\Classes\Totp::CodeAt($secret2fa, $now);
    $post2fa($floodJar, 'wrong', ['action' => 'enable', 'password' => 'FloodPass1!', 'code' => $setupCode]);
    $post2fa($floodJar, $floodCsrf, ['action' => 'enable', 'password' => 'WrongPass1!', 'code' => $setupCode]);
    $post2fa($floodJar, $floodCsrf, ['action' => 'enable', 'password' => 'FloodPass1!', 'code' => '12345']);
    check(!$isOn(), $driver . ' two-factor: setup needs the CSRF token, the password, and a valid code');
    $post2fa($floodJar, $floodCsrf, ['action' => 'enable', 'password' => 'FloodPass1!', 'code' => $setupCode]);
    $codesPage = curlRequest('GET', $setupUrl, $floodJar)['body'];
    preg_match('#<pre class="two-factor-codes">(.*?)</pre>#s', $codesPage, $m);
    $backup2fa = preg_split('/\s+/', $m[1] ?? '', -1, PREG_SPLIT_NO_EMPTY);
    check($isOn() && count($backup2fa) === 10 && !str_contains(curlRequest('GET', $setupUrl, $floodJar)['body'], $backup2fa[0] ?? 'none'), $driver . ' two-factor: backup codes are shown once');

    $signIn2fa = static function (string $password = 'FloodPass1!') use ($baseUrl, $work): array {
        $cookies = $work . DIRECTORY_SEPARATOR . 'two-factor-cookies.txt';
        @unlink($cookies);
        $page = curlRequest('GET', $baseUrl . 'login', $cookies);
        $res = curlRequest('POST', $baseUrl . 'login/process', $cookies, ['username' => 'floodmember', 'password' => $password, 'csrf_token' => extractCsrf($page['body'])], false);
        return [$cookies, $res];
    };
    [$cookies2fa, $res] = $signIn2fa();
    $page = curlRequest('GET', $baseUrl . 'twofactor', $cookies2fa);
    $csrf2fa = extractCsrf($page['body']);
    $signedIn = static fn(): bool => curlRequest('GET', $baseUrl . 'settings', $cookies2fa, null, false)['status'] === 200;
    check(str_ends_with($location($res), '/twofactor') && str_contains($page['body'], 'name="code"') && !$signedIn(), $driver . ' two-factor: the password alone does not sign in');
    $sendCode = static fn(string $code, string $csrf): array => curlRequest('POST', $baseUrl . 'twofactor', $cookies2fa, ['csrf_token' => $csrf, 'code' => $code], false);
    $sendCode($setupCode, $csrf2fa);
    $sendCode($backup2fa[0], 'wrong');
    check(!$signedIn(), $driver . ' two-factor: a used code or a wrong CSRF token does not sign in');
    $sendCode($backup2fa[0], $csrf2fa);
    check($signedIn(), $driver . ' two-factor: a backup code signs in');
    [$cookies2fa, $res] = $signIn2fa();
    $csrf2fa = extractCsrf(curlRequest('GET', $baseUrl . 'twofactor', $cookies2fa)['body']);
    $sendCode($backup2fa[0], $csrf2fa);
    $usedAgain = $signedIn();
    $securityDb->Query('UPDATE bit_two_factor SET last_step = 0 WHERE user_id = ?', $floodUserID);
    $sendCode(App\Classes\Totp::CodeAt($secret2fa, intdiv(time(), App\Classes\Totp::STEP)), $csrf2fa);
    check(!$usedAgain && $signedIn(), $driver . ' two-factor: an app code signs in and used backup codes do not');

    $usersUrl = $baseUrl . 'admin/users';
    $reset2fa = static fn(int $id): array => curlRequest('POST', $usersUrl, $jar, ['csrf_token' => $apiCsrf, 'action' => 'reset_2fa', 'user_id' => $id], false);
    $userList = curlRequest('GET', $usersUrl, $jar)['body'];
    $reset2fa($adminID);
    $res = $reset2fa($floodUserID);
    check(str_contains($userList, 'reset-2fa-user-' . $floodUserID) && $res['status'] === 302 && !$isOn()
        && (int) $securityDb->Query("SELECT COUNT(*) AS total FROM bit_audit_log WHERE action = 'user.reset_2fa'")->FetchArray()['total'] === 1, $driver . ' two-factor: staff can reset a member, but not themselves, and it is audited');

    $rankRow = $securityDb->Query('SELECT * FROM bit_ranks WHERE id = ?', $floodRankID)->FetchArray();
    $securityDb->Query('UPDATE bit_ranks SET rank_require_two_factor = 1 WHERE id = ?', $floodRankID);
    $res = curlRequest('GET', $baseUrl, $floodJar, null, false);
    $api = curlJson($baseUrl . 'api/avatars', $floodJar, [], $floodCsrf);
    $setup = curlRequest('GET', $setupUrl, $floodJar, null, false);
    check($res['status'] === 302 && str_ends_with($location($res), '/twofactor/setup') && $api['status'] === 403 && str_contains($api['body'], 'requires two-factor') && $setup['status'] === 200, $driver . ' two-factor: a rank that requires it sends members to the setup');
    $guest2fa = $work . DIRECTORY_SEPARATOR . 'two-factor-guest.txt';
    check(curlRequest('GET', $baseUrl, $guest2fa, null, false)['status'] === 200, $driver . ' two-factor: guests are not affected by the requirement');
    $securityDb->Query('UPDATE bit_ranks SET rank_require_two_factor = ? WHERE id = ?', (int) $rankRow['rank_require_two_factor'], $floodRankID);
    curlRequest('POST', $baseUrl . 'admin/ranks', $jar, [
        'csrf_token' => $apiCsrf, 'action' => 'create', 'rank_name' => 'Two-factor rank', 'rank_format' => '{username}', 'rank_position' => '1', 'rank_require_two_factor' => '1',
    ], false);
    check((int) ($securityDb->Query("SELECT rank_require_two_factor FROM bit_ranks WHERE rank_name = 'Two-factor rank'")->FetchArray()['rank_require_two_factor'] ?? 0) === 1, $driver . ' two-factor: the rank editor saves the requirement');

    $securityDb->Query('DELETE FROM bit_reports WHERE reporter_id = ?', $floodUserID);
    foreach ($floodThreads as $floodThreadID)
        App\Forum\Controllers\ContentController::DeleteThread($securityDb, $floodThreadID);
    @unlink($floodJar);
    @unlink($guestJar);

    // Security: forgot-password requests are rate limited per IP.
    $forgotJar = $work . DIRECTORY_SEPARATOR . 'forgot-cookies.txt';
    $res = curlRequest('GET', $baseUrl . 'forgot', $forgotJar);
    $forgotCsrf = extractCsrf($res['body']);
    check($res['status'] === 200 && $forgotCsrf !== '', $driver . ' security: forgot-password page renders CSRF token');
    $allowed = 0;
    for ($i = 0; $i < 5; $i++)
    {
        $res = curlRequest('POST', $baseUrl . 'forgot', $forgotJar, [
            'csrf_token' => $forgotCsrf,
            'email' => 'missing-' . $i . '@example.test',
        ], true);
        if ($res['status'] === 200 && !str_contains($res['body'], 'Too many recovery requests'))
            $allowed++;
    }
    $attemptCount = (int) ($securityDb->Query('SELECT COUNT(*) AS total FROM bit_password_reset_attempts')->FetchArray()['total'] ?? 0);
    check(
        $allowed === 5 && $attemptCount === 5,
        $driver . ' security: forgot-password attempts are counted per IP'
    );
    $res = curlRequest('POST', $baseUrl . 'forgot', $forgotJar, [
        'csrf_token' => $forgotCsrf,
        'email' => 'missing-final@example.test',
    ], true);
    $attemptCount = (int) ($securityDb->Query('SELECT COUNT(*) AS total FROM bit_password_reset_attempts')->FetchArray()['total'] ?? 0);
    check(
        $res['status'] === 200
            && str_contains($res['body'], 'Too many recovery requests')
            && $attemptCount === 5,
        $driver . ' security: forgot-password requests are rate limited per IP'
    );

    @unlink($limitedJar);
    @unlink($limitedJar2);
    @unlink($forgotJar);
    $securityDb->Close();

    // Example content renders through public routes when selected.
    if ($includeExamples)
    {
        $res = curlRequest('GET', $baseUrl . 'thread/' . $exampleThreadID . '/page/1', $jar);
        check($res['status'] === 200 && str_contains($res['body'], 'What are you working on this week?') && str_contains($res['body'], 'note-taking setup'), $driver . ' installer: example thread page renders title and replies');
        check(str_contains($res['body'], 'class="mention"') && str_contains($res['body'], '@alice'), $driver . ' installer: example thread renders contained member mentions');
        check(preg_match('/(Fatal error|Uncaught|Parse error|PHP Warning|PHP Notice|PHP Deprecated)/i', $res['body']) !== 1, $driver . ' installer: example thread page has no PHP errors');
        $res = curlRequest('GET', $baseUrl . 'forum/' . $generalForumID . '/page/1', $jar);
        check($res['status'] === 200 && str_contains($res['body'], 'What are you working on this week?'), $driver . ' installer: example forum lists seeded thread');
        check(!str_contains($res['body'], 'data-hover-card="thread"'), $driver . ' hover: thread links no longer request hover previews');
        $res = curlRequest('GET', $baseUrl . 'subforum/' . $bugsSubforumID . '/page/1', $jar);
        check($res['status'] === 200 && str_contains($res['body'], 'Example bug report template'), $driver . ' installer: example subforum lists seeded thread');

        // AJAX new-thread upload returns JSON and resolves inline attachment tokens.
        $inlineFile = $work . DIRECTORY_SEPARATOR . 'inline-note.txt';
        file_put_contents($inlineFile, "Attached note for inline placement.\n");
        $res = curlRequest('POST', $baseUrl . 'post', $jar, [
            'csrf_token' => $apiCsrf,
            'forum' => $generalForumID,
            'thread_title' => 'Inline attachment test thread',
            'content' => 'Hello {{attachment:1}} and @alice - inline attachment check.',
            'attachments[0]' => new CURLFile($inlineFile, 'text/plain', 'inline-note.txt'),
        ], false, ['X-Requested-With: XMLHttpRequest', 'Accept: application/json']);
        $inlinePayload = json_decode($res['body'], true);
        check(
            $res['status'] === 200 && is_array($inlinePayload)
                && !empty($inlinePayload['thread_url'])
                && str_contains((string) $inlinePayload['thread_url'], '/thread/'),
            $driver . ' attachments: AJAX new thread with upload returns JSON thread URL'
        );
        if (!empty($inlinePayload['thread_url']))
        {
            $res = curlRequest('GET', (string) $inlinePayload['thread_url'], $jar);
            $hasErrors = preg_match('/(Fatal error|Uncaught|Parse error|PHP Warning|PHP Notice|PHP Deprecated)/i', $res['body']) === 1;
            check(
                $res['status'] === 200 && !$hasErrors
                    && str_contains($res['body'], 'inline-note.txt')
                    && str_contains($res['body'], '/attachment/')
                    && !str_contains($res['body'], '{{attachment:')
                    && !str_contains($res['body'], 'attachment-list'),
                $driver . ' attachments: inline token renders once inside the post content'
            );
        }
        @unlink($inlineFile);
    }

    // Tools: health, backup, restore.
    $php = PHP_BINARY;
    $healthRun = runCli([$php, $copy . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'bitboard.php', 'health'], $copy);
    check($healthRun['code'] === 0 && str_contains($healthRun['out'], 'Health check passed.'), $driver . ' tools: health passes');
    $modsRun = runCli([$php, $copy . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'bitboard.php', 'mods'], $copy);
    check($modsRun['code'] === 0, $driver . ' tools: mods command succeeds');

    $backupExt = $driver === 'sqlite' ? 'sqlite' : 'sql';
    $backupFile = $copy . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'backups' . DIRECTORY_SEPARATOR . 'test-backup-' . $suffix . '.' . $backupExt;
    $backupRun = runCli([$php, $copy . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'bitboard.php', 'backup', $backupFile], $copy);
    check($backupRun['code'] === 0 && is_file($backupFile) && filesize($backupFile) > 0, $driver . ' tools: backup creates a non-empty file' . ($backupRun['code'] !== 0 ? ' (' . $backupRun['err'] . ')' : ''));

    if ($driver === 'sqlite')
    {
        $sameBackupRun = runCli([$php, $copy . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'bitboard.php', 'backup', $sqliteAbs], $copy);
        check($sameBackupRun['code'] !== 0 && str_contains($sameBackupRun['err'], 'different'), $driver . ' tools: backup refuses to overwrite the live SQLite database file');
    }

    $mutateDb = App\Classes\Database::FromConfig($testConfig);
    $mutateDb->Query("UPDATE bit_settings SET forum_name = ? WHERE settings_key = 'core'", 'Changed Before Restore');
    $mutateDb->Close();

    $restoreRefuse = runCli([$php, $copy . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'bitboard.php', 'restore', $backupFile], $copy);
    check($restoreRefuse['code'] !== 0, $driver . ' tools: restore refuses non-empty database without --force');

    $checkDb = App\Classes\Database::FromConfig($testConfig);
    $mutatedSettings = $checkDb->Query("SELECT forum_name FROM bit_settings WHERE settings_key = 'core'")->FetchArray();
    check(($mutatedSettings['forum_name'] ?? '') === 'Changed Before Restore', $driver . ' tools: refused restore leaves data unchanged');
    $checkDb->Close();

    $restoreRun = runCli([$php, $copy . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'bitboard.php', 'restore', $backupFile, '--force'], $copy);
    check($restoreRun['code'] === 0, $driver . ' tools: restore --force succeeds' . ($restoreRun['code'] !== 0 ? ' (' . $restoreRun['err'] . ')' : ''));

    $restoredDb = App\Classes\Database::FromConfig($testConfig);
    $restoredSettings = $restoredDb->Query("SELECT forum_name FROM bit_settings WHERE settings_key = 'core'")->FetchArray();
    check(($restoredSettings['forum_name'] ?? '') === 'Installed Flow Forum', $driver . ' tools: restore recovers data');
    $restoredDb->Close();

    // Bundled mods: enable, boot, migrate, and exercise chat + social login.
    $enableChat = App\Classes\Mods\ModManager::SetEnabled('chat', true);
    $enableSocial = App\Classes\Mods\ModManager::SetEnabled('social-login', true);
    check(!empty($enableChat['ok']) && !empty($enableSocial['ok']), $driver . ' mods: bundled mods can be enabled');
    App\Classes\Mods\ModManager::SetSetting('social-login', 'discord_client_id', 'demo-client');
    App\Classes\Mods\ModManager::SetSetting('social-login', 'discord_client_secret', 'demo-secret');

    $res = curlRequest('GET', $baseUrl, $jar);
    check($res['status'] === 200 && str_contains($res['body'], 'bb-chat'), $driver . ' mods: chat widget renders after boot');
    check(preg_match('/(Fatal error|Uncaught|Parse error|PHP Warning|PHP Notice|PHP Deprecated)/i', $res['body']) !== 1, $driver . ' mods: home has no PHP errors after mod boot');
    $csrf = extractCsrf($res['body']);

    $res = curlRequest('POST', $baseUrl . 'mod/chat/typing', $jar, ['csrf_token' => $csrf]);
    $decoded = json_decode($res['body'], true);
    check($res['status'] === 200 && is_array($decoded) && ($decoded['ok'] ?? false) === true, $driver . ' mods: chat typing endpoint works' . ($res['status'] !== 200 ? ' (' . substr($res['body'], 0, 200) . ')' : ''));

    $chatMessage = 'Portable chat message ' . $suffix;
    $res = curlRequest('POST', $baseUrl . 'mod/chat/post', $jar, ['csrf_token' => $csrf, 'message' => $chatMessage]);
    $decoded = json_decode($res['body'], true);
    $chatMessageId = (int) ($decoded['message']['id'] ?? 0);
    check($res['status'] === 200 && is_array($decoded) && ($decoded['ok'] ?? false) === true && $chatMessageId > 0, $driver . ' mods: chat post endpoint works' . ($res['status'] !== 200 ? ' (' . substr($res['body'], 0, 200) . ')' : ''));

    $res = curlRequest('GET', $baseUrl . 'mod/chat/messages', $jar);
    $decoded = json_decode($res['body'], true);
    check($res['status'] === 200 && is_array($decoded) && ($decoded['ok'] ?? false) === true && str_contains($res['body'], $chatMessage), $driver . ' mods: chat messages endpoint returns posted message');

    $res = curlRequest('POST', $baseUrl . 'mod/chat/delete', $jar, ['csrf_token' => $csrf, 'message_id' => $chatMessageId]);
    $decoded = json_decode($res['body'], true);
    check($res['status'] === 200 && is_array($decoded) && ($decoded['ok'] ?? false) === true, $driver . ' mods: chat delete endpoint works');

    $res = curlRequest('GET', $baseUrl . 'admin/ext/chat/', $jar);
    check($res['status'] === 200 && preg_match('/(Fatal error|Uncaught|Parse error|PHP Warning|PHP Notice|PHP Deprecated)/i', $res['body']) !== 1, $driver . ' mods: chat admin page renders');

    $socialJar = $work . DIRECTORY_SEPARATOR . 'social-cookies.txt';
    $res = curlRequest('GET', $baseUrl . 'login', $socialJar);
    check($res['status'] === 200 && stripos($res['body'], 'Discord') !== false && str_contains($res['body'], 'social-login'), $driver . ' mods: social login renders configured provider button');
    @unlink($socialJar);

    $stateFile = $copy . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'mods.json';
    $modState = json_decode((string) @file_get_contents($stateFile), true);
    check(($modState['schema']['chat'] ?? 0) === 3, $driver . ' mods: chat migrations record schema version 3');
    check(empty($modState['errors']['chat']) && empty($modState['errors']['social-login']), $driver . ' mods: no mod boot errors recorded');

    $modDb = App\Classes\Database::FromConfig($testConfig);
    check($modDb->TableExists('bit_mod_chat_messages') && $modDb->TableExists('bit_mod_chat_typing'), $driver . ' mods: chat tables exist');
    if ($driver === 'mysql')
    {
        $extra = $modDb->Query("SELECT EXTRA AS extra FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bit_mod_chat_typing' AND COLUMN_NAME = 'updated_at'")->FetchArray();
        check(stripos((string) ($extra['extra'] ?? ''), 'on update') === false, $driver . ' mods: chat typing timestamp has no implicit ON UPDATE');
    }
    $modDb->Close();
}

finally
{
    $status = proc_get_status($proc);
    if (is_array($status) && !empty($status['pid']))
    {
        if (PHP_OS_FAMILY === 'Windows')
            exec('taskkill /F /T /PID ' . (int) $status['pid'] . ' >NUL 2>&1');
        else
            proc_terminate($proc, 9);
    }
    @proc_close($proc);

    $logText = is_file($serverLog) ? (string) file_get_contents($serverLog) : '';
    check(preg_match('/(Fatal error|Uncaught|Parse error|PHP Warning|PHP Notice|PHP Deprecated)/i', $logText) !== 1, $driver . ' installer: server log has no PHP errors');
    if (preg_match('/(Fatal error|Uncaught|Parse error|PHP Warning|PHP Notice|PHP Deprecated)/i', $logText) === 1)
        echo "SERVER LOG:\n" . $logText . "\n";

    if ($driver === 'mysql')
    {
        try
        {
            $drop = new mysqli($sourceConfig['host'], $sourceConfig['user'], $sourceConfig['pass']);

            if (!$drop->connect_errno)
            {
                $drop->query('DROP DATABASE IF EXISTS ' . $mysqlName);
                $drop->close();
            }
        }
        catch (Throwable $ignored)
        {
        }
    }

    if ($failed === 0)
    {
        usleep(200000);
        removeTree($work);
    }
    else
        fwrite(STDERR, 'Debug copy left at: ' . $work . PHP_EOL);
}

if ($failed > 0)
{
    fwrite(STDERR, $failed . ' test(s) failed.' . PHP_EOL);
    exit(1);
}

echo PHP_EOL . 'All installer flow tests passed for ' . $driver . ' (' . $scenario . ').' . PHP_EOL;
exit(0);
