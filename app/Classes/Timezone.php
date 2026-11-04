<?php

declare(strict_types=1);

namespace App\Classes;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Converts stored MySQL timestamps into the configured forum timezone.
 *
 * Database timestamps are written by MySQL in the server timezone. PHP keeps
 * that timezone as its default, while display dates are converted to the site
 * timezone chosen in the admin settings.
 */
class Timezone
{
    private static string $storage = 'UTC';
    private static string $display = 'UTC';

    public static function Initialize(?string $display): void
    {
        self::$storage = date_default_timezone_get();
        self::$display = self::IsValid((string) $display) ? (string) $display : self::$storage;
    }

    public static function Storage(): string
    {
        return self::$storage;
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

    public static function DateTime(string $timestamp): DateTimeImmutable
    {
        $value = new DateTimeImmutable($timestamp, new DateTimeZone(self::$storage));

        return $value->setTimezone(new DateTimeZone(self::$display));
    }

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

?>
