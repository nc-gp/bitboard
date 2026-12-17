<?php

declare(strict_types=1);

use App\Classes\EmailUtils;
use App\Classes\UrlManager;

require_once dirname(__DIR__) . '/auto_loader.php';

$_SERVER['HTTP_HOST'] = 'request.example';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['HTTPS'] = 'off';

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

function expectInvalidArgument(callable $callback, string $message): void
{
    try
    {
        $callback();
        check(false, $message);
    }
    catch (InvalidArgumentException $e)
    {
        check(true, $message);
    }
    catch (Throwable $e)
    {
        check(false, $message . ' (got ' . get_class($e) . ')');
    }
}

// Email validation rejects control characters and header-breaking payloads.
check(EmailUtils::Validate('member@example.com'), 'email: ordinary address is valid');
check(EmailUtils::Validate('flow_author@example.test'), 'email: .test address is valid');
check(!EmailUtils::Validate(''), 'email: empty address is rejected');
check(!EmailUtils::Validate("user@example.com\r\nBcc: evil@example.com"), 'email: CRLF header injection is rejected');
check(!EmailUtils::Validate("user@example.com\nX-Test: yes.com"), 'email: LF header injection is rejected');
check(!EmailUtils::Validate('user name@example.com'), 'email: whitespace is rejected');
check(!EmailUtils::Validate('missing-at.example.com'), 'email: malformed address is rejected');
check(!EmailUtils::Validate(str_repeat('a', 250) . '@example.com'), 'email: overlong address is rejected');

// Canonical base URL overrides the request Host header and normalizes paths.
check(UrlManager::GetPath() === 'http://request.example/', 'url: default path uses request host');

try
{
    UrlManager::SetBaseUrl('https://forum.example.com/community');
    check(UrlManager::GetPath() === 'https://forum.example.com/community/', 'url: configured base URL wins over Host header');
    check(UrlManager::ThreadUrl(7, 'welcome') === 'https://forum.example.com/community/thread/7/welcome/page/1', 'url: generated thread URLs use the canonical base URL');

    expectInvalidArgument(static fn () => UrlManager::SetBaseUrl('javascript:alert(1)'), 'url: non-HTTP scheme is rejected');
    expectInvalidArgument(static fn () => UrlManager::SetBaseUrl('https://user:pass@example.com'), 'url: credentials in base URL are rejected');
    expectInvalidArgument(static fn () => UrlManager::SetBaseUrl('https://example.com/path?query=1'), 'url: query strings in base URL are rejected');
    expectInvalidArgument(static fn () => UrlManager::SetBaseUrl('https://example.com/../outside'), 'url: traversal paths in base URL are rejected');
    expectInvalidArgument(static fn () => UrlManager::SetBaseUrl("https://example.com/pa\r\nth"), 'url: control characters in base URL are rejected');
}
finally
{
    UrlManager::SetBaseUrl('');
}

check(UrlManager::GetPath() === 'http://request.example/', 'url: clearing base URL restores request-derived path');

if ($failed > 0)
{
    fwrite(STDERR, $failed . ' test(s) failed.' . PHP_EOL);
    exit(1);
}

echo PHP_EOL . 'All security tests passed.' . PHP_EOL;
exit(0);
