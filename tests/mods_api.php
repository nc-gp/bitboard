<?php

declare(strict_types=1);

use App\Classes\Mods\ModManager;

require_once dirname(__DIR__) . '/auto_loader.php';

$_SERVER['HTTP_HOST'] = 'localhost';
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

function expectException(callable $callback, string $message): void
{
    try
    {
        $callback();
        check(false, $message);
    }
    catch (Throwable $e)
    {
        check(true, $message);
    }
}

// Slug validation.
check(ModManager::IsValidSlug('chat'), 'lowercase slug is valid');
check(ModManager::IsValidSlug('chat-2_test'), 'slug with separators is valid');
check(!ModManager::IsValidSlug('Chat'), 'uppercase slug is rejected');
check(!ModManager::IsValidSlug('../chat'), 'path traversal slug is rejected');
check(!ModManager::IsValidSlug(''), 'empty slug is rejected');

// URL builders.
check(ModManager::RouteUrl('testmod', '') === 'http://localhost/mod/testmod/', 'public route root URL');
check(ModManager::RouteUrl('testmod', 'messages') === 'http://localhost/mod/testmod/messages', 'public route URL');
check(ModManager::AdminRouteUrl('testmod', '', 'admin') === 'http://localhost/admin/ext/testmod/', 'admin route root URL');
check(ModManager::AdminRouteUrl('testmod', 'settings', 'admin') === 'http://localhost/admin/ext/testmod/settings', 'admin route URL');
expectException(static fn (): string => ModManager::RouteUrl('testmod', 'Bad Path'), 'invalid public route path throws');
expectException(static fn (): string => ModManager::AdminRouteUrl('testmod', 'Bad Path', 'admin'), 'invalid admin route path throws');

// Public routes.
ModManager::AddRoute('testmod', 'ping', static fn (array $context): array => ['ok' => true], [
    'methods' => ['GET'],
    'json' => true,
]);
expectException(static function (): void {
    ModManager::AddRoute('testmod', 'ping', static fn (): array => []);
}, 'duplicate public route throws');
expectException(static function (): void {
    ModManager::AddRoute('testmod', 'bad', static fn (): array => [], ['unknown' => true]);
}, 'unknown route option throws');
expectException(static function (): void {
    ModManager::AddRoute('testmod', 'Bad', static fn (): array => []);
}, 'invalid public route path throws');

// Admin routes and navigation.
ModManager::AddAdminRoute('testmod', 'settings', static fn (array $context): string => 'ok', [
    'permission' => 1,
    'json' => true,
]);
expectException(static function (): void {
    ModManager::AddAdminRoute('testmod', 'settings', static fn (): string => '');
}, 'duplicate admin route throws');
ModManager::AddAdminNav('testmod', 'Test', 'settings', 'ti-message', ['permission' => 1, 'position' => 5]);
expectException(static function (): void {
    ModManager::AddAdminNav('testmod', 'Test', 'settings', 'ti-message');
}, 'duplicate admin nav throws');
expectException(static function (): void {
    ModManager::AddAdminNav('testmod', 'Bad', 'other', 'not-an-icon');
}, 'invalid admin nav icon throws');

// Theme variables.
ModManager::AddThemeVariable('testmod', 'widget', 'hello');
check(ModManager::HasThemeVariable('testmod.widget'), 'theme variable is registered');
check(ModManager::ResolveThemeVariable('testmod.widget') === 'hello', 'theme variable resolves');
expectException(static function (): void {
    ModManager::AddThemeVariable('testmod', 'widget', 'again');
}, 'duplicate theme variable throws');

// Filters: priority ordering and exception isolation.
$filterOrder = [];
ModManager::AddFilter('testmod', 'test.filter', static function (mixed $value) use (&$filterOrder): string {
    $filterOrder[] = 'late';
    return (string) $value . 'a';
}, 20);
ModManager::AddFilter('testmod', 'test.filter', static function (mixed $value) use (&$filterOrder): string {
    $filterOrder[] = 'early';
    return (string) $value . 'b';
}, 10);

check(ModManager::ApplyFilter('test.filter', 'x') === 'xba', 'filters run in priority order');
check($filterOrder === ['early', 'late'], 'filter order sequence');

ModManager::AddFilter('testmod', 'test.filter_fail', static function (): string {
    throw new RuntimeException('filter failure');
}, 10);
ModManager::AddFilter('testmod', 'test.filter_fail', static fn (mixed $value): string => (string) $value . 'ok', 20);
check(ModManager::ApplyFilter('test.filter_fail', '') === 'ok', 'failing filter is isolated');

// Events: priority ordering and exception isolation.
$eventOrder = [];
ModManager::Listen('testmod', 'test.event', static function (array $payload) use (&$eventOrder): void {
    $eventOrder[] = 'late';
}, 20);
ModManager::Listen('testmod', 'test.event', static function (array $payload) use (&$eventOrder): void {
    $eventOrder[] = 'early';
}, 10);

ModManager::Dispatch('test.event', ['ok' => true]);
check($eventOrder === ['early', 'late'], 'events run in priority order');

$eventRan = false;
ModManager::Listen('testmod', 'test.event_fail', static function (): void {
    throw new RuntimeException('event failure');
}, 10);
ModManager::Listen('testmod', 'test.event_fail', static function () use (&$eventRan): void {
    $eventRan = true;
}, 20);

ModManager::Dispatch('test.event_fail');
check($eventRan, 'failing event listener is isolated');

// Settings groups: bundled manifest and temporary schema validation fixtures.
$social = ModManager::Inspect('social-login');
check($social['valid'], 'social-login manifest with setting groups is valid');
check(array_column($social['setting_groups'], 'id') === ['discord', 'google', 'github'], 'social-login declares provider setting groups');
$socialGroups = array_column($social['settings'], 'group', 'key');
check(
    ($socialGroups['discord_client_id'] ?? '') === 'discord'
        && ($socialGroups['google_redirect_uri'] ?? '') === 'google'
        && ($socialGroups['github_allow_signup'] ?? '') === 'github',
    'social-login settings reference their provider group'
);

$fixtureSlug = 'zz_settings_group_test';
$fixtureDir = dirname(__DIR__) . '/app/mods/' . $fixtureSlug;
$cleanupFixture = static function () use ($fixtureDir): void {
    foreach (glob($fixtureDir . '/*') ?: [] as $file)
        @unlink($file);

    if (is_dir($fixtureDir))
        @rmdir($fixtureDir);
};
register_shutdown_function($cleanupFixture);
$cleanupFixture();
mkdir($fixtureDir, 0777, true);
file_put_contents($fixtureDir . '/Mod.php', "<?php\n\nreturn static function (\$mod): void {};\n");
$fixtureManifest = [
    'name' => 'Settings Group Test',
    'slug' => $fixtureSlug,
    'api' => 1,
    'setting_groups' => [
        ['id' => 'alpha', 'label' => 'Alpha', 'description' => 'First group', 'icon' => 'ti-brand-discord'],
        ['id' => 'beta', 'label' => 'Beta'],
    ],
    'settings' => [
        ['key' => 'alpha_one', 'group' => 'alpha', 'label' => 'One', 'type' => 'text', 'default' => ''],
        ['key' => 'beta_one', 'group' => 'beta', 'label' => 'Two', 'type' => 'checkbox', 'default' => true],
        ['key' => 'plain_one', 'label' => 'Plain', 'type' => 'text', 'default' => ''],
    ],
];
$writeFixture = static function (array $manifest) use ($fixtureDir, $fixtureSlug): void {
    file_put_contents($fixtureDir . '/mod.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    ModManager::ForgetManifest($fixtureSlug);
};
$writeFixture($fixtureManifest);
$fixture = ModManager::Inspect($fixtureSlug);
check($fixture['valid'], 'grouped mod manifest is valid');
check(array_column($fixture['setting_groups'], 'id') === ['alpha', 'beta'], 'setting groups preserve declaration order');
$fixtureGroups = array_column($fixture['settings'], 'group', 'key');
check(
    ($fixtureGroups['alpha_one'] ?? '') === 'alpha'
        && ($fixtureGroups['beta_one'] ?? '') === 'beta'
        && ($fixtureGroups['plain_one'] ?? null) === '',
    'settings keep their group ids and ungrouped defaults'
);
$fixtureManifest['settings'][0]['group'] = 'missing';
$writeFixture($fixtureManifest);
$invalidGroup = ModManager::Inspect($fixtureSlug);
check(!$invalidGroup['valid'] && str_contains($invalidGroup['error'], 'Unknown setting group'), 'unknown setting group reference is rejected');
$fixtureManifest['settings'][0]['group'] = 'alpha';
$fixtureManifest['setting_groups'][0]['icon'] = 'not-an-icon';
$writeFixture($fixtureManifest);
$invalidIcon = ModManager::Inspect($fixtureSlug);
check(!$invalidIcon['valid'] && str_contains($invalidIcon['error'], 'Invalid setting group icon'), 'invalid setting group icon is rejected');
$fixtureManifest['setting_groups'][0]['icon'] = 'ti-brand-discord';
$fixtureManifest['setting_groups'][1]['id'] = 'alpha';
$writeFixture($fixtureManifest);
$duplicateGroup = ModManager::Inspect($fixtureSlug);
check(!$duplicateGroup['valid'] && str_contains($duplicateGroup['error'], 'Duplicate setting group id'), 'duplicate setting group id is rejected');
$cleanupFixture();

if ($failed > 0)
{
    fwrite(STDERR, $failed . ' test(s) failed.' . PHP_EOL);
    exit(1);
}

echo PHP_EOL . 'All mod API tests passed.' . PHP_EOL;
exit(0);
