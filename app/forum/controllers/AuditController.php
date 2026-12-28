<?php

declare(strict_types=1);

namespace App\Forum\Controllers;

use Throwable;

use App\Classes\Database;
use App\Classes\Request;
use App\Classes\Timezone;
use App\Classes\Schema;
use App\Classes\SessionManager;
use App\Classes\Translator;

/**
 * Persistent audit trail for administrative and moderation actions.
 */
class AuditController
{
    public const LABELS = [
        'settings.update' => 'Settings updated',
        'settings.registration' => 'Registration settings updated',
        'settings.branding' => 'Logo and banner updated',
        'settings.accent' => 'Accent color updated',
        'settings.limits' => 'Limit settings updated',
        'settings.attachments' => 'Attachment settings updated',
        'settings.mail' => 'Mail settings updated',
        'audit.prune' => 'Audit log pruned',
        'avatars.update' => 'Avatar settings updated',
        'category.create' => 'Category created',
        'category.update' => 'Category updated',
        'category.delete' => 'Category deleted',
        'forum.create' => 'Forum created',
        'forum.update' => 'Forum updated',
        'forum.delete' => 'Forum deleted',
        'subforum.create' => 'Subforum created',
        'subforum.update' => 'Subforum updated',
        'subforum.delete' => 'Subforum deleted',
        'prefix.create' => 'Prefix created',
        'prefix.update' => 'Prefix updated',
        'prefix.delete' => 'Prefix deleted',
        'rank.create' => 'Rank created',
        'rank.update' => 'Rank updated',
        'rank.delete' => 'Rank deleted',
        'user.update' => 'User updated',
        'user.activate' => 'User activated',
        'user.reset_2fa' => 'Two-factor authentication reset',
        'user.ban' => 'User banned',
        'user.unban' => 'User unbanned',
        'address.ban' => 'Address banned',
        'address.unban' => 'Address ban lifted',
        'thread.pin' => 'Thread pinned',
        'thread.unpin' => 'Thread unpinned',
        'thread.lock' => 'Thread locked',
        'thread.unlock' => 'Thread unlocked',
        'thread.move' => 'Thread moved',
        'thread.edit' => 'Thread edited',
        'thread.delete' => 'Thread deleted',
        'post.edit' => 'Post edited',
        'post.delete' => 'Post deleted',
        'report.resolved' => 'Report resolved',
        'report.dismissed' => 'Report dismissed',
        'pending.approve' => 'Post approved',
        'pending.reject' => 'Post rejected',
    ];

    public static function CreateTable(Database $db): void
    {
        Schema::CreateTable($db, 'bit_audit_log');
    }

    public static function Log(
        Database $db,
        string $action,
        string $details,
        string $targetType = '',
        int $targetID = 0
    ): void
    {
        try
        {
            $actorID = 0;

            if (SessionManager::IsLogged())
                $actorID = SessionManager::UserId();

            $ip = mb_substr(Request::Ip(), 0, 64);

            $db->Query('INSERT INTO bit_audit_log
                (actor_id, action, target_type, target_id, details, ip_address)
                VALUES (?,?,?,?,?,?)',
                [
                    $actorID,
                    mb_substr($action, 0, 64),
                    mb_substr($targetType, 0, 32),
                    $targetID,
                    mb_substr($details, 0, 1000),
                    $ip,
                ]
            );
        }
        catch (Throwable $e)
        {
            // Auditing must never break the action it is recording.
            error_log('BitBoard audit log failed: ' . $e->getMessage());
        }
    }

    private static function BuildWhere(string $action, string $actorSearch, array &$parameters): string
    {
        $where = '1 = 1';

        if ($action !== '')
        {
            $where .= ' AND l.action = ?';
            $parameters[] = $action;
        }

        if ($actorSearch !== '')
        {
            $where .= ' AND a.username LIKE ?';
            $parameters[] = '%' . $actorSearch . '%';
        }

        return $where;
    }

    public static function Count(Database $db, string $action, string $actorSearch): int
    {
        $parameters = [];
        $where = self::BuildWhere($action, $actorSearch, $parameters);
        $sql = 'SELECT COUNT(*) AS total
            FROM bit_audit_log AS l
            LEFT JOIN bit_accounts AS a ON a.id = l.actor_id
            WHERE ' . $where;

        $row = count($parameters) > 0
            ? $db->Query($sql, $parameters)->FetchArray()
            : $db->Query($sql)->FetchArray();

        return (int) ($row['total'] ?? 0);
    }

    public static function GetPage(
        Database $db,
        string $action,
        string $actorSearch,
        int $offset,
        int $limit
    ): array
    {
        $parameters = [];
        $where = self::BuildWhere($action, $actorSearch, $parameters);
        $parameters[] = $limit;
        $parameters[] = $offset;

        return $db->Query('SELECT l.*, a.username AS actor_name
            FROM bit_audit_log AS l
            LEFT JOIN bit_accounts AS a ON a.id = l.actor_id
            WHERE ' . $where . '
            ORDER BY l.id DESC
            LIMIT ? OFFSET ?', $parameters)->FetchAll();
    }

    public static function GetForExport(Database $db, string $action, string $actorSearch): array
    {
        $parameters = [];
        $where = self::BuildWhere($action, $actorSearch, $parameters);
        $sql = 'SELECT l.*, a.username AS actor_name
            FROM bit_audit_log AS l
            LEFT JOIN bit_accounts AS a ON a.id = l.actor_id
            WHERE ' . $where . '
            ORDER BY l.id DESC';

        return count($parameters) > 0
            ? $db->Query($sql, $parameters)->FetchAll()
            : $db->Query($sql)->FetchAll();
    }

    public static function Prune(Database $db, int $days): int
    {
        $days = max(1, min(3650, $days));
        $cutoff = Timezone::StorageTimestamp(time() - ($days * 86400));

        $row = $db->Query('SELECT COUNT(*) AS total FROM bit_audit_log WHERE created_at < ?', $cutoff)->FetchArray();
        $total = (int) ($row['total'] ?? 0);

        if ($total > 0)
            $db->Query('DELETE FROM bit_audit_log WHERE created_at < ?', $cutoff);

        return $total;
    }

    public static function GetActions(Database $db): array
    {
        return $db->Query('SELECT DISTINCT action FROM bit_audit_log
            ORDER BY action ASC')->FetchAll();
    }

    public static function Label(string $action): string
    {
        $key = 'admin.audit.' . str_replace('.', '_', $action);

        if (Translator::Has($key))
            return Translator::Get($key);

        return self::LABELS[$action] ?? $action;
    }
}
