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

if ($failed > 0)
{
    fwrite(STDERR, $failed . ' test(s) failed.' . PHP_EOL);
    exit(1);
}

echo PHP_EOL . 'All mod API tests passed.' . PHP_EOL;
exit(0);
