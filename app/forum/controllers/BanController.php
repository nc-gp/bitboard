<?php

declare(strict_types=1);

namespace App\Forum\Controllers;

use App\Classes\Database;
use App\Classes\Timezone;
use App\Classes\Schema;
use App\Classes\Mods\ModManager;
use App\Classes\RelativeTime;
use App\Classes\Translator;

/**
 * Stores ban and suspension records, including reasons and optional expiry.
 */
class BanController
{
    public const DURATIONS = [
        0 => 'Permanent',
        1 => '1 day',
        3 => '3 days',
        7 => '7 days',
        14 => '14 days',
        30 => '30 days',
        90 => '90 days',
    ];

    public static function CreateTable(Database $db): void
    {
        Schema::CreateTable($db, 'bit_user_bans');
    }

    /**
     * Get the active ban for a user, or an empty array when the user is not banned.
     */
    public static function GetActiveForUser(Database $db, int $userID): array
    {
        return $db->Query('SELECT b.*, i.username AS issuer_name
            FROM bit_user_bans AS b
            LEFT JOIN bit_accounts AS i ON i.id = b.issued_by
            WHERE b.user_id = ?
                AND b.lifted_at IS NULL
                AND (b.expires_at IS NULL OR b.expires_at > ?)
            ORDER BY b.id DESC
            LIMIT 1', $userID, Timezone::StorageNow())->FetchArray();
    }

    public static function HasActive(Database $db, int $userID): bool
    {
        return !empty(self::GetActiveForUser($db, $userID));
    }

    public static function GetByID(Database $db, int $banID): array
    {
        return $db->Query('SELECT b.*, u.username AS user_name, i.username AS issuer_name, l.username AS lifter_name
            FROM bit_user_bans AS b
            JOIN bit_accounts AS u ON u.id = b.user_id
            LEFT JOIN bit_accounts AS i ON i.id = b.issued_by
            LEFT JOIN bit_accounts AS l ON l.id = b.lifted_by
            WHERE b.id = ?
            LIMIT 1', $banID)->FetchArray();
    }

    public static function Create(
        Database $db,
        int $userID,
        int $issuedBy,
        string $reason,
        int $durationDays
    ): int
    {
        $expiresAt = null;

        if ($durationDays > 0)
        {
            $expiresAt = Timezone::StorageNow('+' . $durationDays . ' days');

            $db->Query('INSERT INTO bit_user_bans
                (user_id, issued_by, reason, expires_at)
                VALUES (?,?,?,?)',
                [$userID, $issuedBy, $reason, $expiresAt]
            );
        }
        else
        {
            $db->Query('INSERT INTO bit_user_bans
                (user_id, issued_by, reason)
                VALUES (?,?,?)',
                [$userID, $issuedBy, $reason]
            );
        }

        $banID = (int) $db->LastInsertID();

        ModManager::Dispatch('user.banned', [
            'ban_id' => $banID,
            'user_id' => $userID,
            'issued_by' => $issuedBy,
            'reason' => $reason,
            'duration_days' => $durationDays,
            'expires_at' => $expiresAt,
        ]);

        return $banID;
    }

    public static function Lift(Database $db, int $banID, int $liftedBy): void
    {
        $ban = $db->Query('SELECT user_id FROM bit_user_bans WHERE id = ? LIMIT 1', $banID)->FetchArray();
        $userID = (int) ($ban['user_id'] ?? 0);

        $now = Timezone::StorageNow();

        $db->Query('UPDATE bit_user_bans
            SET lifted_at = ?, lifted_by = ?
            WHERE id = ?
                AND lifted_at IS NULL
                AND (expires_at IS NULL OR expires_at > ?)',
            $now,
            $liftedBy,
            $banID,
            $now
        );

        if ($userID <= 0 || $db->AffectedRows() < 1)
            return;

        ModManager::Dispatch('user.unbanned', [
            'ban_id' => $banID,
            'user_id' => $userID,
            'lifted_by' => $liftedBy,
        ]);
    }

    public static function LiftActiveForUser(Database $db, int $userID, int $liftedBy): bool
    {
        $ban = self::GetActiveForUser($db, $userID);

        if (empty($ban))
            return false;

        self::Lift($db, (int) $ban['id'], $liftedBy);

        return true;
    }

    public static function Count(Database $db, string $status): int
    {
        $row = $db->Query(
            'SELECT COUNT(*) AS total FROM bit_user_bans AS b WHERE ' . self::StatusWhere($status),
            self::StatusParameters($status)
        )->FetchArray();

        return (int) ($row['total'] ?? 0);
    }

    public static function GetPage(Database $db, string $status, int $offset, int $limit): array
    {
        $parameters = self::StatusParameters($status);
        $parameters[] = $limit;
        $parameters[] = $offset;

        return $db->Query('SELECT b.*,
                u.username AS user_name,
                r.rank_position AS user_rank_position,
                i.username AS issuer_name,
                l.username AS lifter_name
            FROM bit_user_bans AS b
            JOIN bit_accounts AS u ON u.id = b.user_id
            JOIN bit_ranks AS r ON r.id = u.rank_id
            LEFT JOIN bit_accounts AS i ON i.id = b.issued_by
            LEFT JOIN bit_accounts AS l ON l.id = b.lifted_by
            WHERE ' . self::StatusWhere($status) . '
            ORDER BY b.id DESC
            LIMIT ? OFFSET ?', $parameters)->FetchAll();
    }

    public static function StatusWhere(string $status): string
    {
        return match ($status)
        {
            'active' => 'b.lifted_at IS NULL AND (b.expires_at IS NULL OR b.expires_at > ?)',
            'expired' => 'b.lifted_at IS NULL AND b.expires_at IS NOT NULL AND b.expires_at <= ?',
            'lifted' => 'b.lifted_at IS NOT NULL',
            default => '1 = 1',
        };
    }

    /**
     * @return array<int, string>
     */
    private static function StatusParameters(string $status): array
    {
        return in_array($status, ['active', 'expired'], true) ? [Timezone::StorageNow()] : [];
    }

    public static function Status(array $ban): string
    {
        if (!empty($ban['lifted_at']))
            return 'lifted';

        if (!empty($ban['expires_at']))
        {
            $expires = Timezone::StorageDateTime($ban['expires_at']);

            if ($expires->getTimestamp() <= time())
                return 'expired';
        }

        return 'active';
    }

    public static function DurationLabel(int $durationDays): string
    {
        $key = 'admin.durations.d' . $durationDays;

        return Translator::Has($key) ? Translator::Get($key) : (self::DURATIONS[$durationDays] ?? Translator::Get('banned.permanent'));
    }

    public static function ExpiryLabel(?string $expiresAt): string
    {
        if ($expiresAt === null || trim($expiresAt) === '')
            return Translator::Get('banned.permanent');

        try
        {
            Timezone::StorageDateTime($expiresAt);
        }
        catch (\Exception $e)
        {
            return $expiresAt;
        }

        return RelativeTime::Format($expiresAt, false);
    }
}
