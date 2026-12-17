<?php

declare(strict_types=1);

namespace App\Classes;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Converts stored UTC timestamps into the configured forum timezone.
 *
 * All database timestamps are stored in UTC as "Y-m-d H:i:s" text values
 * (SQLite) or TIMESTAMP values read through a UTC session (MySQL). Display
 * dates are converted to the configured site/member timezone.
 */
class Timezone
{
    private const STORAGE = 'UTC';
    private static string $display = 'UTC';

    public static function Initialize(?string $display): void
    {
        self::$display = self::IsValid((string) $display) ? (string) $display : self::STORAGE;
    }

    public static function Storage(): string
    {
        return self::STORAGE;
    }

    public static function Display(): string
    {
        return self::$display;
    }

    public static function IsValid(string $timezone): bool
    {
        return $timezone !== '' && in_array($timezone, self::Available(), true);
    }

    /**
     * @return string[]
     */
    public static function Available(): array
    {
        $identifiers = DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC);
        array_unshift($identifiers, 'UTC');

        return array_values(array_unique($identifiers));
    }

    /**
     * Current UTC timestamp in the documented storage format.
     */
    public static function StorageNow(string $modifier = ''): string
    {
        $now = new DateTimeImmutable('now', new DateTimeZone(self::STORAGE));

        if ($modifier !== '')
            $now = $now->modify($modifier);

        return $now->format('Y-m-d H:i:s');
    }

    /**
     * Convert a UNIX timestamp into the storage format (UTC).
     */
    public static function StorageTimestamp(int $timestamp): string
    {
        return (new DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new DateTimeZone(self::STORAGE))
            ->format('Y-m-d H:i:s');
    }

    /**
     * Parse a stored timestamp as UTC without converting it for display.
     */
    public static function StorageDateTime(string $timestamp): DateTimeImmutable
    {
        return new DateTimeImmutable($timestamp, new DateTimeZone(self::STORAGE));
    }

    /**
     * Convert an instant into the storage format (UTC).
     */
    public static function ToStorage(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone(self::STORAGE))->format('Y-m-d H:i:s');
    }

    /**
     * Convert a stored UTC timestamp into the display timezone.
     */
    public static function DateTime(string $timestamp): DateTimeImmutable
    {
        return self::StorageDateTime($timestamp)->setTimezone(new DateTimeZone(self::$display));
    }

    /**
     * Current time in the display timezone.
     */
    public static function Now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone(self::$display));
    }

    public static function Iso(string $timestamp): string
    {
        try
        {
            return self::DateTime($timestamp)->format(DATE_ATOM);
        }
        catch (\Exception $e)
        {
            return self::Now()->format(DATE_ATOM);
        }
    }

    public static function IsoTimestamp(int $timestamp): string
    {
        return (new DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new DateTimeZone(self::$display))
            ->format(DATE_ATOM);
    }
}
