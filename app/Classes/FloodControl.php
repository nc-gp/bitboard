<?php

declare(strict_types=1);

namespace App\Classes;

/**
 * Minimum delay between repeated posts, searches, and reports.
 *
 * Members are tracked by account and guests by IP address. Staff are exempt.
 * Each actor has one row per action, so the table stays small.
 */
final class FloodControl
{
    public const POST = 'post';
    public const SEARCH = 'search';
    public const REPORT = 'report';

    /** Action => settings column and default delay in seconds. */
    public const SETTINGS = [
        self::POST => ['column' => 'flood_post_delay', 'default' => 15],
        self::SEARCH => ['column' => 'flood_search_delay', 'default' => 5],
        self::REPORT => ['column' => 'flood_report_delay', 'default' => 30],
    ];

    public const MAX_DELAY = 3600;

    private const RETENTION = 86400; // 1 day

    /**
     * Configured delay for an action in seconds. Zero disables the limit.
     */
    public static function Delay(object $settings, string $action): int
    {
        $setting = self::SETTINGS[$action];

        return max(0, min(self::MAX_DELAY, (int) ($settings->{$setting['column']} ?? $setting['default'])));
    }

    /**
     * Claim an action for the current visitor.
     *
     * @return int Seconds left to wait, or zero when the action may proceed.
     */
    public static function Attempt(Database $db, object $settings, string $action): int
    {
        if (SessionManager::IsStaff())
            return 0;

        return self::Claim($db, $action, self::CurrentActor(), self::Delay($settings, $action));
    }

    /**
     * Give the claim back when the action could not be completed.
     */
    public static function Release(Database $db, string $action): void
    {
        if (SessionManager::IsStaff())
            return;

        try
        {
            $db->Query('DELETE FROM bit_flood_control WHERE action_key = ? AND actor_key = ?', $action, self::CurrentActor());
        }
        catch (\Throwable $e)
        {
            error_log('BitBoard flood control release failed: ' . $e->getMessage());
        }
    }

    /**
     * Atomically record an action unless the previous one is too recent.
     *
     * @return int Seconds left to wait, or zero when the action was recorded.
     */
    public static function Claim(Database $db, string $action, string $actor, int $delay): int
    {
        if ($delay <= 0)
            return 0;

        try
        {
            $now = time();

            $db->Query(
                'UPDATE bit_flood_control SET acted_at = ? WHERE action_key = ? AND actor_key = ? AND acted_at <= ?',
                Timezone::StorageTimestamp($now),
                $action,
                $actor,
                Timezone::StorageTimestamp($now - $delay)
            );

            if ($db->AffectedRows() > 0)
                return 0;

            $db->Upsert(
                'bit_flood_control',
                ['action_key', 'actor_key', 'acted_at'],
                [$action, $actor, Timezone::StorageTimestamp($now)],
                ['action_key', 'actor_key']
            );

            if ($db->AffectedRows() > 0)
            {
                $db->Query('DELETE FROM bit_flood_control WHERE acted_at < ?', Timezone::StorageTimestamp($now - self::RETENTION));
                return 0;
            }

            $row = $db->Query(
                'SELECT acted_at FROM bit_flood_control WHERE action_key = ? AND actor_key = ?',
                $action,
                $actor
            )->FetchArray();

            if (empty($row))
                return 0;

            $last = Timezone::StorageDateTime((string) $row['acted_at'])->getTimestamp();

            return max(1, min($delay, $last + $delay - $now));
        }
        catch (\Throwable $e)
        {
            error_log('BitBoard flood control check failed: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Localized message with the remaining time.
     */
    public static function Message(string $action, int $seconds): string
    {
        $minutes = $seconds >= 120;
        $count = $minutes ? (int) ceil($seconds / 60) : $seconds;

        return Translator::Get('flood.' . $action, [
            'time' => $count . ' ' . Translator::Choice($minutes ? 'time.minute' : 'time.second', $count),
        ]);
    }

    private static function CurrentActor(): string
    {
        if (SessionManager::IsLogged())
            return 'user:' . SessionManager::UserId();

        $ip = Request::Ip();

        return 'ip:' . (filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : 'unknown');
    }
}
