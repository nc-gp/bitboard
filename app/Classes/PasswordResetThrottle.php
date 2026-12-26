<?php

declare(strict_types=1);

namespace App\Classes;

/**
 * Per-IP throttling for forgot-password requests.
 *
 * Attempts are stored in a small table that is created lazily for existing
 * installations, matching the registration and login throttle tables.
 */
final class PasswordResetThrottle
{
    public const WINDOW = 900; // 15 minutes
    public const IP_MAX_ATTEMPTS = 5;

    private const RETENTION = 604800; // 7 days

    public static function CreateTable(Database $db): void
    {
        Schema::CreateTable($db, 'bit_password_reset_attempts');
    }

    /**
     * Check whether this IP has reached the forgot-password request limit.
     */
    public static function IsIpBlocked(Database $db, string $ip): bool
    {
        try
        {
            self::EnsureTable($db);

            $row = $db->Query(
                'SELECT COUNT(*) AS total FROM bit_password_reset_attempts
                WHERE ip = ? AND attempted_at >= ?',
                self::NormalizeIp($ip),
                Timezone::StorageTimestamp(time() - self::WINDOW)
            )->FetchArray();

            return (int) ($row['total'] ?? 0) >= self::IP_MAX_ATTEMPTS;
        }
        catch (\Throwable $e)
        {
            error_log('BitBoard password reset throttle check failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Record one forgot-password request from this IP.
     */
    public static function RecordAttempt(Database $db, string $ip): void
    {
        try
        {
            self::EnsureTable($db);

            $db->Query(
                'INSERT INTO bit_password_reset_attempts (ip, attempted_at) VALUES (?, ?)',
                self::NormalizeIp($ip),
                Timezone::StorageNow()
            );

            $db->Query(
                'DELETE FROM bit_password_reset_attempts WHERE attempted_at < ?',
                Timezone::StorageTimestamp(time() - self::RETENTION)
            );
        }
        catch (\Throwable $e)
        {
            error_log('BitBoard password reset throttle write failed: ' . $e->getMessage());
        }
    }

    private static function EnsureTable(Database $db): void
    {
        if (!$db->TableExists('bit_password_reset_attempts'))
            self::CreateTable($db);
    }

    private static function NormalizeIp(string $ip): string
    {
        $ip = trim($ip);

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : 'unknown';
    }
}

?>
