<?php

declare(strict_types=1);

use App\Classes\EmailUtils;
use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\Translator;
use App\Classes\UrlManager;
use App\Classes\UsernameUtils;
use App\Forum\Controllers\AttachmentController;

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

// Usernames use the documented 4-32 character limit (UTF-8 aware).
check(UsernameUtils::Validate('abcd'), 'username: four characters is valid');
check(UsernameUtils::Validate('四字名字'), 'username: four multibyte characters is valid');
check(!UsernameUtils::Validate('abc'), 'username: three characters is rejected');
check(!UsernameUtils::Validate('a中'), 'username: two multibyte characters (four bytes) is rejected');
check(UsernameUtils::Validate(str_repeat('a', 32)), 'username: 32 characters is valid');
check(!UsernameUtils::Validate(str_repeat('a', 33)), 'username: 33 characters is rejected');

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

// Request and session wrappers keep HTTP and session input centralized.
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SERVER['HTTPS'] = 'on';
$_SERVER['HTTP_REFERER'] = 'https://forum.example.com/thread/1';
$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
$_GET = ['raw' => '  value  ', 'flag' => ''];
$_POST = ['title' => '  hello  ', 'secret' => '  keep  '];
$_COOKIE = ['bb_locale' => 'pl'];
$_FILES = ['upload' => ['name' => 'a.txt', 'size' => 1]];

check(Request::Ip() === '203.0.113.9', 'request: client IP is exposed');
check(Request::IsSecure(), 'request: HTTPS flag is detected');
check(Request::Query('raw') === '  value  ', 'request: query values stay raw');
check(Request::HasQuery('flag') && !Request::HasQuery('missing'), 'request: query presence is detected');
check(Request::Post('title') === 'hello', 'request: form values are trimmed');
check(Request::RawPost('secret') === '  keep  ', 'request: raw form values are preserved');
check(Request::File('upload')['name'] === 'a.txt' && Request::File('missing') === null, 'request: uploaded files are read safely');
check(Request::Cookie('bb_locale') === 'pl', 'request: cookies are read safely');
check(Request::Header('Referer') === 'https://forum.example.com/thread/1', 'request: headers are read safely');
check(Request::IsAjax(), 'request: AJAX header detection works');

$_SESSION = [];
SessionManager::Put('probe', ['value' => 42]);
check(SessionManager::Has('probe') && SessionManager::Get('probe')['value'] === 42, 'session: values can be stored and read');
SessionManager::Forget('probe');
check(!SessionManager::Has('probe') && SessionManager::Get('probe', 'fallback') === 'fallback', 'session: values can be forgotten');
SessionManager::AddInformation('probe', 'Saved', false, '1, 2, 3');
$probeInfo = SessionManager::GetInformation('probe');
check($probeInfo !== null && ($probeInfo['msg'] ?? '') === 'Saved' && ($probeInfo['rgb'] ?? '') === '1, 2, 3', 'session: flash information is readable');
SessionManager::RemoveInformation('probe');
check(SessionManager::GetInformation('probe') === null, 'session: removed flash information is gone');

// Browser language detection never overrides a manual choice.
check(Translator::FromAcceptLanguage('pl-PL,pl;q=0.9,en;q=0.8') === 'pl', 'locale: regional browser language matches');
check(Translator::FromAcceptLanguage('en;q=0.4, PL;q=0.9') === 'pl', 'locale: highest quality wins');
check(Translator::FromAcceptLanguage('de-DE,de;q=0.9,en;q=0.5') === 'en', 'locale: unsupported languages are skipped');
check(Translator::FromAcceptLanguage('pl;q=0, *;q=0.5') === null, 'locale: rejected and wildcard languages are ignored');
check(Translator::FromAcceptLanguage('') === null && Translator::FromAcceptLanguage('../pl') === null, 'locale: empty and malformed headers are ignored');
check(Translator::Resolve('en', 'pl', 'pl', 'pl') === 'en', 'locale: member preference wins');
check(Translator::Resolve('', 'en', 'pl', 'pl') === 'en', 'locale: switcher cookie wins over the browser');
check(Translator::Resolve('', 'xx', 'pl', 'en') === 'pl', 'locale: browser language is used without a valid choice');
check(Translator::Resolve('', '', 'de', 'pl') === 'pl', 'locale: site default is the last resort');

// Both locale files must offer the same keys and placeholders. Plural forms may differ.
$flattenLocale = static function (array $strings, string $prefix = '') use (&$flattenLocale): array {
    $flat = [];

    foreach ($strings as $key => $value)
    {
        if (is_array($value) && !array_key_exists('other', $value))
            $flat += $flattenLocale($value, $prefix . $key . '.');
        else
        {
            preg_match_all('/\{\w+\}/', is_array($value) ? (string) $value['other'] : (string) $value, $matches);
            $placeholders = array_unique($matches[0]);
            sort($placeholders);
            $flat[$prefix . $key] = implode(',', $placeholders);
        }
    }

    ksort($flat);

    return $flat;
};
$englishKeys = $flattenLocale(require dirname(__DIR__) . '/app/locales/en.php');
$polishKeys = $flattenLocale(require dirname(__DIR__) . '/app/locales/pl.php');
check($englishKeys === $polishKeys, 'locale: English and Polish share keys and placeholders');

$_SESSION['bb-info-login'] = ['key' => 'auth.session_expired'];
Translator::Init('pl');
check((SessionManager::GetInformation('login')['msg'] ?? '') === 'Twoja sesja wygasła. Zaloguj się ponownie.', 'session: deferred notices use the active locale');
SessionManager::RemoveInformation('login');
Translator::Init('en');

// Inline attachment tokens resolve only to uploaded attachments and escape names.
$inlineHtml = AttachmentController::ResolveInline(
    '<p>Photo {{attachment:1}}, file {{attachment:2}}, missing {{attachment:9}}</p>',
    [
        ['attachment_id' => 7, 'name' => '<b>Photo</b>.png', 'mime' => 'image/png', 'size' => 2048],
        ['attachment_id' => 8, 'name' => 'notes.txt', 'mime' => 'text/plain', 'size' => 512],
    ]
);
check(
    str_contains($inlineHtml, 'src="/attachment/7"') && str_contains($inlineHtml, 'alt="&lt;b&gt;Photo&lt;/b&gt;.png"'),
    'attachments: inline image markup escapes names and uses uploaded IDs'
);
check(
    str_contains($inlineHtml, 'href="/attachment/8"') && str_contains($inlineHtml, 'notes.txt (512 B)') && !str_contains($inlineHtml, '{{attachment:'),
    'attachments: inline file tokens resolve and unknown tokens are removed'
);

if ($failed > 0)
{
    fwrite(STDERR, $failed . ' test(s) failed.' . PHP_EOL);
    exit(1);
}

echo PHP_EOL . 'All security tests passed.' . PHP_EOL;
exit(0);
