<?php

declare(strict_types=1);

namespace App\Classes;

/**
 * The RelativeTime class provides methods for converting a datetime to a human-readable relative time.
 */
class RelativeTime
{
    /**
     * Convert a datetime to a human-readable relative time.
     *
     * @param mixed $datetime The datetime to convert.
     * @param bool  $full     Set to true to include all time units (years, months, weeks, days, hours, minutes, seconds).
     *
     * @return string The relative time in a human-readable format.
     */
    public static function Convert($datetime, $full = false): string
    {
        $now = Timezone::StorageDateTime('now');
        $ago = Timezone::StorageDateTime((string) $datetime);
        $diff = $now->diff($ago);

        // DateInterval is not meant to be extended with ad-hoc properties
        // (deprecated in PHP 8.2), so derive weeks and days separately.
        $string = array(
            'y' => $diff->y,
            'm' => $diff->m,
            'w' => intdiv($diff->d, 7),
            'd' => $diff->d % 7,
            'h' => $diff->h,
            'i' => $diff->i,
            's' => $diff->s,
        );
        $labels = array(
            'y' => 'time.year',
            'm' => 'time.month',
            'w' => 'time.week',
            'd' => 'time.day',
            'h' => 'time.hour',
            'i' => 'time.minute',
            's' => 'time.second',
        );
        foreach ($string as $k => &$v) {
            if ($v) {
                $count = (int) $v;
                $v = $count . ' ' . Translator::Choice($labels[$k], $count);
            } else {
                unset($string[$k]);
            }
        }

        if (!$full) $string = array_slice($string, 0, 1);
        return $string
            ? Translator::Get('time.ago', ['value' => implode(', ', $string)])
            : Translator::Get('time.just_now');
    }

    /**
     * Format a timestamp into a human-readable string.
     *
     * @param string $timestamp The timestamp in the format 'YYYY-MM-DD HH:MM:SS'.
     * @param bool $full Whether to use full month and day names (default is true).
     * @return string The formatted timestamp in the format 'Published Month day, year, at time'.
     */
    public static function Format($timestamp, $full = true): string
    {
        $datetime = Timezone::DateTime($timestamp);
        $month = (int) $datetime->format('n');
        $months = Translator::GetArray($full ? 'time.months_full' : 'time.months_short');
        $monthName = $months[$month - 1] ?? $datetime->format($full ? 'F' : 'M');

        $date = Translator::Get($full ? 'time.date_full' : 'time.date_short', [
            'month' => $monthName,
            'day' => $datetime->format('j'),
            'year' => $datetime->format('Y'),
        ]);

        $time = $datetime->format(Translator::Get('time.clock_format'));

        return Translator::Get('time.date_label', [
            'date' => $date,
            'time' => $time,
        ]);
    }

    /**
     * Format a timestamp as a short month/day label for charts.
     */
    public static function MonthDay(string $timestamp): string
    {
        $datetime = Timezone::DateTime($timestamp);
        $months = Translator::GetArray('time.months_short');
        $monthName = $months[(int) $datetime->format('n') - 1] ?? $datetime->format('M');

        return Translator::Get('time.month_day', [
            'month' => $monthName,
            'day' => $datetime->format('j'),
        ]);
    }

    /**
     * Check if a user is considered active based on a timestamp.
     *
     * @param string $timestamp The timestamp to compare with the current time.
     *
     * @return bool Returns true if the user is considered active (less than 15 minutes have passed since their last activity), otherwise false.
     */
    public static function IsUserActive(string $timestamp): bool
    {
        $userTime = Timezone::StorageDateTime($timestamp);
        $currentTime = Timezone::StorageDateTime('now');
        $timeDifference = $currentTime->getTimestamp() - $userTime->getTimestamp();

        return $timeDifference < 900;
    }

    /**
     * Format a timestamp as an ISO 8601 date for feeds and sitemaps.
     *
     * @param string $timestamp The timestamp to format.
     * @return string The ISO 8601 value.
     */
    public static function Iso(string $timestamp): string
    {
        try
        {
            return Timezone::Iso($timestamp);
        }
        catch (\Exception $e)
        {
            return Timezone::Now()->format(DATE_ATOM);
        }
    }
}

?>