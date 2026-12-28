<?php

declare(strict_types=1);

namespace App\Forum\Controllers;

use Throwable;

use App\Classes\Database;
use App\Classes\Permissions;
use App\Classes\Schema;
use App\Classes\Slug;
use App\Classes\Timezone;
use App\Classes\Translator;
use App\Classes\UrlManager;

/**
 * Threads and replies of new members that wait for staff approval.
 *
 * Held content stays out of bit_threads and bit_posts, so no other page,
 * search, feed, or counter can expose it before it is approved.
 */
class PendingPostController
{
    public const MAX_APPROVAL_POSTS = 100;
    public const MAX_PER_MEMBER = 10;

    private const SELECT = 'SELECT p.*, a.username, r.rank_format,
            t.thread_title AS target_title, t.is_closed AS target_closed,
            f.id AS target_forum_id, f.forum_name, sf.id AS target_subforum_id, sf.subforum_name
        FROM bit_pending_posts AS p
        JOIN bit_accounts AS a ON a.id = p.user_id
        JOIN bit_ranks AS r ON r.id = a.rank_id
        LEFT JOIN bit_threads AS t ON t.id = p.thread_id
        LEFT JOIN bit_forums AS f ON f.id = COALESCE(t.forum_id, p.forum_id)
        LEFT JOIN bit_subforums AS sf ON sf.id = COALESCE(t.subforum_id, p.subforum_id)';

    public static function CreateTable(Database $db): void
    {
        Schema::CreateTable($db, 'bit_pending_posts');
    }

    /**
     * Whether the member still has fewer published posts than their rank requires.
     */
    public static function IsRequired(Database $db, int $userID): bool
    {
        $rank = $db->Query('SELECT r.rank_flags, r.rank_approval_posts
            FROM bit_accounts AS a
            JOIN bit_ranks AS r ON r.id = a.rank_id
            WHERE a.id = ? LIMIT 1', $userID)->FetchArray();

        $required = (int) ($rank['rank_approval_posts'] ?? 0);

        if ($required <= 0 || ((int) $rank['rank_flags'] & Permissions::STAFF) !== 0)
            return false;

        $published = $db->Query('SELECT
                (SELECT COUNT(*) FROM bit_threads WHERE user_id = ?)
                + (SELECT COUNT(*) FROM bit_posts WHERE user_id = ?) AS total', $userID, $userID)->FetchArray();

        return (int) ($published['total'] ?? 0) < $required;
    }

    /**
     * Whether any rank uses approval or something is still waiting.
     */
    public static function IsInUse(Database $db): bool
    {
        $row = $db->Query('SELECT
                (SELECT COUNT(*) FROM bit_ranks WHERE rank_approval_posts > 0)
                + (SELECT COUNT(*) FROM bit_pending_posts) AS total')->FetchArray();

        return (int) ($row['total'] ?? 0) > 0;
    }

    /**
     * Store a new thread, or a reply when a thread ID is given.
     */
    public static function Create(
        Database $db,
        int $userID,
        int $threadID,
        int $forumID,
        int $subforumID,
        int $prefixID,
        string $title,
        string $content,
        string $html
    ): int
    {
        $db->Query('INSERT INTO bit_pending_posts
            (user_id, thread_id, forum_id, subforum_id, prefix_id, title, content, content_html, created_at)
            VALUES (?,?,?,?,?,?,?,?,?)',
            [$userID, $threadID, $forumID, $subforumID, $prefixID, $title, $content, $html, Timezone::StorageNow()]);

        return (int) $db->LastInsertID();
    }

    public static function Count(Database $db): int
    {
        return (int) ($db->Query('SELECT COUNT(*) AS total FROM bit_pending_posts')->FetchArray()['total'] ?? 0);
    }

    public static function CountForUser(Database $db, int $userID): int
    {
        return (int) ($db->Query('SELECT COUNT(*) AS total FROM bit_pending_posts WHERE user_id = ?', $userID)->FetchArray()['total'] ?? 0);
    }

    /**
     * @return array<int, array<string, mixed>> Oldest first.
     */
    public static function GetPage(Database $db, int $offset, int $limit): array
    {
        return $db->Query(self::SELECT . ' ORDER BY p.id ASC LIMIT ? OFFSET ?', $limit, $offset)->FetchAll();
    }

    public static function GetByID(Database $db, int $pendingID): array
    {
        return $db->Query(self::SELECT . ' WHERE p.id = ? LIMIT 1', $pendingID)->FetchArray();
    }

    public static function IsReply(array $pending): bool
    {
        return (int) $pending['thread_id'] > 0;
    }

    /**
     * Title of the new thread, or of the thread the reply belongs to.
     */
    public static function Title(array $pending): string
    {
        return self::IsReply($pending)
            ? (string) ($pending['target_title'] ?? $pending['title'])
            : (string) $pending['title'];
    }

    /**
     * Whether the thread, forum, and subforum of a held post still exist.
     */
    public static function HasTarget(array $pending): bool
    {
        if (self::IsReply($pending))
            return $pending['target_title'] !== null;

        return $pending['target_forum_id'] !== null
            && ((int) $pending['subforum_id'] <= 0 || $pending['target_subforum_id'] !== null);
    }

    /**
     * Where the author came from: the thread, the forum, or the home page.
     */
    public static function TargetUrl(array $pending): string
    {
        if (!self::HasTarget($pending))
            return UrlManager::GetPath();

        if (self::IsReply($pending))
            return UrlManager::ThreadUrl((int) $pending['thread_id'], Slug::FromTitle((string) $pending['target_title']), 1);

        return UrlManager::GetPath() . ((int) $pending['subforum_id'] > 0
            ? 'subforum/' . (int) $pending['subforum_id']
            : 'forum/' . (int) $pending['forum_id']) . '/page/1';
    }

    /**
     * Publish a held post in its author's name.
     *
     * @return array{thread_id:int,post_id:int,url:string}|null Null when someone else handled it first.
     */
    public static function Approve(Database $db, array $pending, int $staffID): ?array
    {
        $pendingID = (int) $pending['id'];
        $authorID = (int) $pending['user_id'];
        $authorName = (string) $pending['username'];
        $title = self::Title($pending);
        $html = (string) $pending['content_html'];
        $threadID = (int) $pending['thread_id'];
        $postID = 0;

        $db->BeginTransaction();

        try
        {
            // Removing the row first lets only one of two simultaneous decisions win.
            if (!self::Take($db, $pendingID))
            {
                $db->RollBack();
                return null;
            }

            if (self::IsReply($pending))
            {
                $postID = PostController::Create($db, $authorID, $threadID, $html);
            }
            else
            {
                $prefixID = (int) $pending['prefix_id'];

                if ($prefixID > 0 && empty(PrefixController::GetPrefixByID($db, $prefixID)))
                    $prefixID = 0;

                $threadID = ThreadController::Create(
                    $db,
                    $authorID,
                    $title,
                    $html,
                    false,
                    false,
                    $prefixID,
                    (int) $pending['forum_id'],
                    (int) $pending['subforum_id']
                );
            }

            $uploaded = AttachmentController::PublishPending($db, $pendingID, $authorID, $threadID, $postID);
            $html = PublishController::ResolveUploads($db, $threadID, $postID, $html, $uploaded);

            $db->Commit();
        }
        catch (Throwable $e)
        {
            $db->RollBack();
            throw $e;
        }

        AttachmentController::DispatchUploaded($uploaded);

        if ($postID > 0)
        {
            $url = PublishController::AnnounceReply(
                $db,
                $postID,
                $threadID,
                $title,
                $authorID,
                $authorName,
                (string) $pending['content'],
                $html
            )['url'];
        }
        else
        {
            $url = PublishController::AnnounceThread(
                $db,
                $threadID,
                $authorID,
                $authorName,
                (int) $pending['forum_id'],
                (int) $pending['subforum_id'],
                (string) $pending['forum_name'],
                (string) ($pending['subforum_name'] ?? ''),
                $title,
                (string) $pending['content'],
                $html
            );
        }

        self::NotifyAuthor($db, $pending, $staffID, 'approved', $url, $threadID, $postID);
        self::ClearStaffNotifications($db);

        return ['thread_id' => $threadID, 'post_id' => $postID, 'url' => $url];
    }

    /**
     * Delete a held post with its files and tell the author.
     *
     * @return bool False when someone else handled it first.
     */
    public static function Reject(Database $db, array $pending, int $staffID, string $reason): bool
    {
        if (!self::Take($db, (int) $pending['id']))
            return false;

        AttachmentController::DeletePending($db, (int) $pending['user_id'], (int) $pending['id']);
        self::NotifyAuthor($db, $pending, $staffID, 'rejected', self::TargetUrl($pending), 0, 0, $reason);
        self::ClearStaffNotifications($db);

        return true;
    }

    /**
     * Remove a held post that could not be stored completely.
     */
    public static function Discard(Database $db, int $pendingID): void
    {
        self::Take($db, $pendingID);
    }

    /**
     * Drop held replies to a thread that is being deleted.
     */
    public static function DeleteForThread(Database $db, int $threadID): void
    {
        $rows = $db->Query('SELECT id, user_id FROM bit_pending_posts WHERE thread_id = ?', $threadID)->FetchAll();

        foreach ($rows as $row)
        {
            if (self::Take($db, (int) $row['id']))
                AttachmentController::DeletePending($db, (int) $row['user_id'], (int) $row['id']);
        }

        if ($rows !== [])
            self::ClearStaffNotifications($db);
    }

    /**
     * Tell staff that something waits. Members of staff who have not read the
     * previous notice do not get another one.
     */
    public static function NotifyStaff(Database $db, array $pending): void
    {
        try
        {
            $staff = $db->Query("SELECT a.id
                FROM bit_accounts AS a
                JOIN bit_ranks AS r ON r.id = a.rank_id
                WHERE a.is_system = 0 AND (r.rank_flags & ?) <> 0
                    AND NOT EXISTS (
                        SELECT 1 FROM bit_notifications AS n
                        WHERE n.user_id = a.id AND n.type = 'post_pending' AND n.is_read = 0
                    )", Permissions::VIEWING_REPORTS)->FetchAll();

            foreach ($staff as $member)
            {
                $userID = (int) $member['id'];
                $message = Translator::GetFor(
                    NotificationController::LocaleFor($db, $userID),
                    self::IsReply($pending) ? 'notifications.pending_reply' : 'notifications.pending_thread',
                    ['actor' => (string) $pending['username'], 'title' => self::Title($pending)]
                );

                NotificationController::Create(
                    $db,
                    $userID,
                    (int) $pending['user_id'],
                    'post_pending',
                    0,
                    0,
                    mb_substr($message, 0, 255),
                    UrlManager::GetPath() . 'pending/page/1'
                );
            }
        }
        catch (Throwable $e)
        {
            // The post is already held; a missing notice must not lose it.
            error_log('BitBoard approval notification failed: ' . $e->getMessage());
        }
    }

    private static function Take(Database $db, int $pendingID): bool
    {
        return $db->Query('DELETE FROM bit_pending_posts WHERE id = ?', $pendingID)->AffectedRows() === 1;
    }

    private static function NotifyAuthor(
        Database $db,
        array $pending,
        int $staffID,
        string $decision,
        string $url,
        int $threadID,
        int $postID,
        string $reason = ''
    ): void
    {
        try
        {
            $authorID = (int) $pending['user_id'];
            $key = 'notifications.' . (self::IsReply($pending) ? 'reply_' : 'thread_') . $decision . ($reason !== '' ? '_reason' : '');
            $message = Translator::GetFor(NotificationController::LocaleFor($db, $authorID), $key, [
                // A long title must not push the reason out of the stored message.
                'title' => $reason !== '' ? mb_strimwidth(self::Title($pending), 0, 50, '…') : self::Title($pending),
                'reason' => $reason,
            ]);

            NotificationController::Create(
                $db,
                $authorID,
                $staffID,
                'post_' . $decision,
                $threadID,
                $postID,
                mb_strlen($message) > 255 ? mb_substr($message, 0, 254) . '…' : $message,
                $url
            );
        }
        catch (Throwable $e)
        {
            error_log('BitBoard approval notification failed: ' . $e->getMessage());
        }
    }

    /**
     * Unread notices are pointless once the queue is empty.
     */
    private static function ClearStaffNotifications(Database $db): void
    {
        try
        {
            if (self::Count($db) === 0)
                $db->Query("UPDATE bit_notifications SET is_read = 1 WHERE type = 'post_pending' AND is_read = 0");
        }
        catch (Throwable $e)
        {
            error_log('BitBoard approval notification cleanup failed: ' . $e->getMessage());
        }
    }
}
