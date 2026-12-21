<?php

declare(strict_types=1);

use App\Classes\AvatarImporter;
use App\Classes\Database;
use App\Classes\LoginProviders;
use App\Classes\OAuthLogin;
use App\Classes\Schema;

require_once dirname(__DIR__) . '/auto_loader.php';

$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['HTTPS'] = 'off';
$_SERVER['REMOTE_ADDR'] = '203.0.113.20';

$failed = 0;
$cleanupFiles = [];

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

function expectLoginProviderException(callable $callback, string $message): void
{
    try
    {
        $callback();
        check(false, $message);
    }
    catch (App\Classes\LoginProviderException $e)
    {
        check(true, $message);
    }
    catch (Throwable $e)
    {
        check(false, $message . ' (got ' . get_class($e) . ': ' . $e->getMessage() . ')');
    }
}

// Provider callbacks normalize usernames and expose an optional HTTPS avatar URL.
$discord = require dirname(__DIR__) . '/app/mods/social-login/providers/discord.php';
$discordPayload = [
    'id' => '637024054926245939',
    'username' => '4747',
    'global_name' => '47',
    'avatar' => 'a_abcdef0123456789',
    'email' => 'discord@example.test',
    'verified' => true,
];
$discordUser = $discord['user'](static function () use (&$discordPayload): array {
    return [200, $discordPayload];
}, 'token');
check(($discordUser['id'] ?? '') === '637024054926245939', 'discord: numeric user ID is kept as a string');
check(($discordUser['username'] ?? '') === '4747' && ($discordUser['display_name'] ?? '') === '47', 'discord: handle and display name are separate');
check(($discordUser['avatar'] ?? '') === 'https://cdn.discordapp.com/avatars/637024054926245939/a_abcdef0123456789.gif?size=128', 'discord: animated avatar URL is built');
check(($discordUser['email'] ?? '') === 'discord@example.test', 'discord: verified email is returned');

$discordPayload['avatar'] = '0123456789abcdef';
$discordUser = $discord['user'](static function () use (&$discordPayload): array {
    return [200, $discordPayload];
}, 'token');
check(($discordUser['avatar'] ?? '') === 'https://cdn.discordapp.com/avatars/637024054926245939/0123456789abcdef.png?size=128', 'discord: static avatar URL uses png');

$discordPayload['avatar'] = null;
$discordUser = $discord['user'](static function () use (&$discordPayload): array {
    return [200, $discordPayload];
}, 'token');
check(($discordUser['avatar'] ?? null) === '', 'discord: missing avatar becomes an empty URL');

$github = require dirname(__DIR__) . '/app/mods/social-login/providers/github.php';
$githubUser = $github['user'](static function (string $method, string $url): array {
    if (str_ends_with($url, '/user/emails'))
        return [200, [['email' => 'octo@example.test', 'primary' => true, 'verified' => true]]];

    return [200, ['id' => 123, 'login' => 'octocat', 'name' => 'The Octocat', 'avatar_url' => 'https://avatars.githubusercontent.com/u/123?v=4']];
}, 'token');
check(($githubUser['username'] ?? '') === 'octocat' && ($githubUser['display_name'] ?? '') === 'The Octocat', 'github: login and display name are read');
check(($githubUser['avatar'] ?? '') === 'https://avatars.githubusercontent.com/u/123?v=4', 'github: avatar URL is returned');

$google = require dirname(__DIR__) . '/app/mods/social-login/providers/google.php';
$googleUser = $google['user'](static function (): array {
    return [200, [
        'sub' => 'google-123',
        'name' => 'Jane Doe',
        'email' => 'jane@example.test',
        'email_verified' => true,
        'picture' => 'https://lh3.googleusercontent.com/a/jane=s96-c',
    ]];
}, 'token');
check(($googleUser['username'] ?? '') === 'Jane Doe' && ($googleUser['email'] ?? '') === 'jane@example.test', 'google: profile fields are read');
check(($googleUser['avatar'] ?? '') === 'https://lh3.googleusercontent.com/a/jane=s96-c', 'google: picture URL is returned');

// The provider handle is preferred over a short or free-form display name.
check(OAuthLogin::PreferredUsername(['username' => '4747', 'display_name' => '47']) === '4747', 'oauth: username is preferred over display name');
check(OAuthLogin::PreferredUsername(['username' => '', 'display_name' => 'Alice']) === 'Alice', 'oauth: display name is used when username is missing');

// Avatar bytes follow forum avatar rules and are cleaned up on request.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
$avatarRules = (object) [
    'avatar_uploads' => true,
    'avatar_max_size' => 2048,
    'avatar_formats' => 'png',
    'avatar_max_width' => 0,
    'avatar_max_height' => 0,
];
$avatarName = AvatarImporter::FromBytes($png, $avatarRules);
$avatarPath = is_string($avatarName) ? dirname(__DIR__) . '/assets/images/avatars/' . $avatarName : '';
check(is_string($avatarName) && str_ends_with($avatarName, '.png') && is_file($avatarPath), 'avatar import: valid png is stored');
check(AvatarImporter::FromBytes('not an image', $avatarRules) === null, 'avatar import: invalid bytes are rejected');
check(AvatarImporter::FromBytes($png, (object) array_merge((array) $avatarRules, ['avatar_formats' => 'jpg'])) === null, 'avatar import: disallowed formats are rejected');
check(AvatarImporter::FromBytes($png, (object) array_merge((array) $avatarRules, ['avatar_uploads' => false])) === null, 'avatar import: disabled avatar uploads are respected');
check(AvatarImporter::FromUrl('http://example.test/avatar.png', $avatarRules) === null, 'avatar import: non-HTTPS URLs are rejected');
check(AvatarImporter::FromUrl('https://user:pass@example.test/avatar.png', $avatarRules) === null, 'avatar import: URLs with credentials are rejected');
check(AvatarImporter::FromUrl('https://example.test:8443/avatar.png', $avatarRules) === null, 'avatar import: non-standard ports are rejected');

if ($avatarPath !== '')
{
    AvatarImporter::Delete($avatarName);
    check(!is_file($avatarPath), 'avatar import: Delete removes an imported file');
}

// Account creation uses sanitized, unique usernames and stores provider links.
$relativePath = 'app/storage/bb_social_login_test_' . bin2hex(random_bytes(4)) . '.sqlite';
$dbPath = dirname(__DIR__) . '/' . $relativePath;

foreach ([$dbPath, $dbPath . '-wal', $dbPath . '-shm', $dbPath . '-journal'] as $file)
    $cleanupFiles[] = $file;

$db = null;

try
{
    $db = Database::FromConfig(['driver' => 'sqlite', 'path' => $relativePath]);
    Schema::CreateCurrentSchema($db);
    $db->Query("INSERT INTO bit_ranks (id, rank_name, rank_format, rank_flags) VALUES (?, ?, ?, ?)", 1, 'User', '{username}', 0);

    foreach (['alice', 'octocat', '4747', '47_1', 'member'] as $index => $username)
    {
        $db->Query(
            'INSERT INTO bit_accounts (username, pass, email, rank_id) VALUES (?, ?, ?, ?)',
            $username,
            '-',
            'existing' . $index . '@example.test',
            1
        );
    }

    check(LoginProviders::AvailableUsername($db, 'alice') === 'alice_1', 'provider username: colliding name gets a suffix');
    check(LoginProviders::AvailableUsername($db, '47') === '47_2', 'provider username: short name keeps its base and gets a valid suffix');
    check(LoginProviders::AvailableUsername($db, '47_1') === '47_1_1', 'provider username: short colliding base gets another suffix');
    check(LoginProviders::AvailableUsername($db, '!!!') === 'member_1', 'provider username: unusable name falls back to member');
    check(LoginProviders::AvailableUsername($db, 'a') === 'a_10', 'provider username: one-character base is padded to a valid length');
    $longName = LoginProviders::AvailableUsername($db, str_repeat('x', 60));
    check(strlen($longName) <= 32 && str_starts_with($longName, 'xxxxxxxx'), 'provider username: long names are capped to 32 characters');

    $forumData = (object) [
        'registration_enabled' => true,
        'registration_email_mode' => 'off',
        'registration_email_domains' => '',
        'registration_ip_limit' => 10,
        'avatar_uploads' => true,
        'avatar_max_size' => 2048,
        'avatar_formats' => 'jpg,png,webp,gif',
        'avatar_max_width' => 0,
        'avatar_max_height' => 0,
    ];

    $userId = LoginProviders::RegisterUser(
        $db,
        $forumData,
        'discord',
        '637024054926245939',
        '47',
        'discord-member@example.test',
        '47'
    );
    $account = $db->Query('SELECT id, username, avatar, email_verified_at FROM bit_accounts WHERE id = ? LIMIT 1', $userId)->FetchArray();
    check(($account['username'] ?? '') === '47_2', 'provider registration: short provider name does not become generic member');
    check(($account['avatar'] ?? '') === 'default.webp', 'provider registration: missing avatar keeps the default');
    check(!empty($account['email_verified_at']), 'provider registration: account is created verified');
    check(LoginProviders::FindUser($db, 'discord', '637024054926245939') === $userId, 'provider registration: identity is linked to the new account');

    $link = $db->Query('SELECT display_name FROM bit_login_links WHERE provider = ? AND user_id = ? LIMIT 1', 'discord', $userId)->FetchArray();
    check(($link['display_name'] ?? '') === '47', 'provider registration: display name is stored on the link');

    $secondUserId = LoginProviders::RegisterUser(
        $db,
        $forumData,
        'discord',
        '637024054926245940',
        '4747',
        'discord-second@example.test',
        '47',
        'http://insecure.example/avatar.png'
    );
    $secondAccount = $db->Query('SELECT username, avatar FROM bit_accounts WHERE id = ? LIMIT 1', $secondUserId)->FetchArray();
    check(($secondAccount['username'] ?? '') === '4747_1', 'provider registration: colliding provider handle gets a suffix');
    check(($secondAccount['avatar'] ?? '') === 'default.webp', 'provider registration: invalid avatar URL falls back without blocking signup');

    expectLoginProviderException(
        static fn (): int => LoginProviders::RegisterUser($db, $forumData, 'discord', '637024054926245941', 'another', 'discord-member@example.test'),
        'provider registration: duplicate email is refused'
    );
}
finally
{
    if ($db instanceof Database)
        $db->Close();

    foreach ($cleanupFiles as $file)
    {
        if (is_file($file))
            @unlink($file);
    }
}

if ($failed > 0)
{
    fwrite(STDERR, $failed . ' test(s) failed.' . PHP_EOL);
    exit(1);
}

echo PHP_EOL . 'All social login tests passed.' . PHP_EOL;
exit(0);
