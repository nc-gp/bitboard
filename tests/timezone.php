<?php

declare(strict_types=1);

use App\Classes\Database;
use App\Classes\RelativeTime;
use App\Classes\Timezone;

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

$originalPhpTimezone = date_default_timezone_get();
date_default_timezone_set('America/New_York');

try
{
    Timezone::Initialize('Europe/Berlin');

    check(Timezone::Storage() === 'UTC', 'storage timezone is always UTC');
    check(Timezone::Display() === 'Europe/Berlin', 'display timezone uses configured site timezone');
    check(date_default_timezone_get() === 'America/New_York', 'Timezone initialization does not depend on PHP default timezone');

    $nowUtc = Timezone::StorageNow();
    $nowTimestamp = (new DateTimeImmutable($nowUtc, new DateTimeZone('UTC')))->getTimestamp();
    check(abs($nowTimestamp - time()) <= 2, 'StorageNow returns current UTC time');
    check(Timezone::StorageTimestamp(gmmktime(10, 0, 0, 7, 15, 2026)) === '2026-07-15 10:00:00', 'StorageTimestamp formats UTC');
    check(Timezone::StorageDateTime('2026-07-15 10:00:00')->getTimezone()->getName() === 'UTC', 'StorageDateTime parses values as UTC');

    $toStorage = new DateTimeImmutable('2026-07-15 12:00:00', new DateTimeZone('Europe/Berlin'));
    check(Timezone::ToStorage($toStorage) === '2026-07-15 10:00:00', 'ToStorage converts an instant to UTC');

    check(
        Timezone::DateTime('2026-07-15 10:00:00')->format('Y-m-d H:i:s') === '2026-07-15 12:00:00',
        'summer UTC timestamp converts to CEST display time'
    );
    check(
        Timezone::Iso('2026-07-15 10:00:00') === '2026-07-15T12:00:00+02:00',
        'summer UTC timestamp converts to ISO with CEST offset'
    );
    check(
        Timezone::DateTime('2026-01-15 10:00:00')->format('Y-m-d H:i:s') === '2026-01-15 11:00:00',
        'winter UTC timestamp converts to CET display time'
    );
    check(
        Timezone::Iso('2026-01-15 10:00:00') === '2026-01-15T11:00:00+01:00',
        'winter UTC timestamp converts to ISO with CET offset'
    );

    // Europe/Berlin switches from CET (+01:00) to CEST (+02:00) on 2026-03-29 at 01:00 UTC.
    check(
        Timezone::Iso('2026-03-29 00:30:00') === '2026-03-29T01:30:00+01:00',
        'DST spring transition before switch keeps winter offset'
    );
    check(
        Timezone::Iso('2026-03-29 01:30:00') === '2026-03-29T03:30:00+02:00',
        'DST spring transition after switch uses summer offset'
    );

    // Europe/Berlin switches back from CEST to CET on 2026-10-25 at 01:00 UTC.
    check(
        Timezone::Iso('2026-10-25 00:30:00') === '2026-10-25T02:30:00+02:00',
        'DST autumn transition before switch keeps summer offset'
    );
    check(
        Timezone::Iso('2026-10-25 01:30:00') === '2026-10-25T02:30:00+01:00',
        'DST autumn transition after switch uses winter offset'
    );

    Timezone::Initialize('America/New_York');
    check(
        Timezone::DateTime('2026-01-15 10:00:00')->format('Y-m-d H:i:s') === '2026-01-15 05:00:00',
        'winter UTC timestamp converts to a negative-offset display timezone'
    );
    check(
        Timezone::DateTime('2026-07-15 10:00:00')->format('Y-m-d H:i:s') === '2026-07-15 06:00:00',
        'summer UTC timestamp converts to a negative-offset display timezone'
    );

    Timezone::Initialize('Not/A-Timezone');
    check(Timezone::Display() === 'UTC', 'invalid display timezone falls back to UTC');
    check(
        Timezone::DateTime('2026-07-15 10:00:00')->format('Y-m-d H:i:s') === '2026-07-15 10:00:00',
        'UTC display timezone leaves stored timestamps unchanged'
    );

    Timezone::Initialize('Europe/Berlin');
    check(RelativeTime::IsUserActive(Timezone::StorageTimestamp(time() - 60)), 'RelativeTime detects a recently active UTC timestamp');
    check(!RelativeTime::IsUserActive(Timezone::StorageTimestamp(time() - 1000)), 'RelativeTime rejects an old UTC timestamp');

    // MySQL session must be pinned to UTC regardless of PHP/server timezones.
    require dirname(__DIR__) . '/app/config.php';

    $db = Database::FromConfig($config);
    $session = $db->Query('SELECT @@session.time_zone AS tz, NOW() AS db_now, UTC_TIMESTAMP() AS utc_now')->FetchArray();
    check(($session['tz'] ?? '') === '+00:00', 'MySQL session timezone is pinned to +00:00');
    check(($session['db_now'] ?? '') === ($session['utc_now'] ?? ''), 'MySQL NOW() matches UTC_TIMESTAMP() under the pinned session');

    $db->Query('CREATE TEMPORARY TABLE bb_timezone_test (id INT NOT NULL PRIMARY KEY, ts TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
    $stored = Timezone::StorageNow();
    $db->Query('INSERT INTO bb_timezone_test (id, ts) VALUES (?, ?)', 1, $stored);
    $row = $db->Query('SELECT ts FROM bb_timezone_test WHERE id = 1')->FetchArray();
    check(($row['ts'] ?? '') === $stored, 'MySQL TIMESTAMP values are written and read as UTC');
    $db->Query('DROP TEMPORARY TABLE IF EXISTS bb_timezone_test');
    $db->Close();
}
finally
{
    date_default_timezone_set($originalPhpTimezone);
}

if ($failed > 0)
{
    fwrite(STDERR, $failed . ' test(s) failed.' . PHP_EOL);
    exit(1);
}

echo PHP_EOL . 'All timezone tests passed.' . PHP_EOL;
exit(0);
