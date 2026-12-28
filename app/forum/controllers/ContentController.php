<?php

declare(strict_types=1);

namespace App\Forum\Controllers;

use RuntimeException;
use Throwable;

use App\Classes\Database;
use App\Classes\Timezone;
use App\Classes\Permissions;
use App\Classes\Mods\ModManager;
use App\Classes\SessionManager;

/**
 * Content editing, history, and permanent deletion helpers.
 */
class ContentController
{
    public static function CanEditThread(int $authorID): bool
    {
        return SessionManager::HasPermission(Permissions::EDITING_THREADS)
            && (self::IsAuthor($authorID) || SessionManager::IsStaff());
    }

    public static function CanDeleteThread(int $authorID): bool
    {
        return SessionManager::HasPermission(Permissions::DELETING_THREADS)
            && (self::IsAuthor($authorID) || SessionManager::IsStaff());
    }

    public static function CanEditPost(int $authorID): bool
    {
        return SessionManager::HasPermission(Permissions::EDITING_POSTS)
            && (self::IsAuthor($authorID) || SessionManager::IsStaff());
    }

    public static function CanDeletePost(int $authorID): bool
    {
        return SessionManager::HasPermission(Permissions::DELETING_POSTS)
            && (self::IsAuthor($authorID) || SessionManager::IsStaff());
    }

    private static function IsAuthor(int $authorID): bool
    {
        return SessionManager::IsLogged()
            && SessionManager::UserId() === $authorID;
    }

    public static function UpdateThread(Database $db, int $threadID, int $editorID, string $title, string $content, int $prefixID = 0): void
    {
        $now = Timezone::StorageNow();
        $db->BeginTransaction();

        try
        {
            $thread = $db->Query('SELECT thread_title, thread_content FROM bit_threads
                WHERE id = ?' . $db->LockClause(), $threadID)->FetchArray();

            if (empty($thread))
                throw new RuntimeException('The thread could not be loaded.');

            $db->Query('INSERT INTO bit_thread_edits (thread_id, user_id, thread_title, thread_content, edited_at)
                VALUES (?, ?, ?, ?, ?)', $threadID, $editorID, $thread['thread_title'], $thread['thread_content'], $now);

            $db->Query('UPDATE bit_threads SET thread_title = ?, thread_content = ?, prefix_id = ?, thread_edited_timestamp = ? WHERE id = ?',
                $title, $content, $prefixID, $now, $threadID);

            $db->Commit();
        }
        catch (Throwable $e)
        {
            $db->RollBack();
            throw $e;
        }

        ModManager::Dispatch('thread.updated', [
            'thread_id' => $threadID,
            'user_id' => $editorID,
            'title' => $title,
            'old_title' => (string) ($thread['thread_title'] ?? ''),
            'content' => $content,
            'old_content' => (string) ($thread['thread_content'] ?? ''),
            'prefix_id' => $prefixID,
        ]);
    }

    public static function UpdatePost(Database $db, int $postID, int $editorID, string $content): void
    {
        $now = Timezone::StorageNow();
        $db->BeginTransaction();

        try
        {
            $post = $db->Query('SELECT post_content, thread_id FROM bit_posts
                WHERE id = ?' . $db->LockClause(), $postID)->FetchArray();

            if (empty($post))
                throw new RuntimeException('The post could not be loaded.');

            $db->Query('INSERT INTO bit_post_edits (post_id, user_id, post_content, edited_at) VALUES (?, ?, ?, ?)',
                $postID, $editorID, $post['post_content'], $now);

            $db->Query('UPDATE bit_posts SET post_content = ?, post_edited_timestamp = ? WHERE id = ?', $content, $now, $postID);

            $db->Commit();
        }
        catch (Throwable $e)
        {
            $db->RollBack();
            throw $e;
        }

        ModManager::Dispatch('post.updated', [
            'post_id' => $postID,
            'thread_id' => (int) ($post['thread_id'] ?? 0),
            'user_id' => $editorID,
            'content' => $content,
            'old_content' => (string) ($post['post_content'] ?? ''),
        ]);
    }

    /**
     * Permanently delete a thread. Foreign keys cascade to posts, likes, edit
     * history, subscriptions, read positions, and reports; notifications are
     * removed explicitly because their target columns use 0 as "none".
     */
    public static function DeleteThread(Database $db, int $threadID): void
    {
        $db->BeginTransaction();

        try
        {
            NotificationController::DeleteForThread($db, $threadID);
            $db->Query('DELETE FROM bit_threads WHERE id = ?', $threadID);

            $db->Commit();
        }
        catch (Throwable $e)
        {
            $db->RollBack();
            throw $e;
        }

        try
        {
            AttachmentController::DeleteForThread($db, $threadID);
            PendingPostController::DeleteForThread($db, $threadID);
        }
        catch (Throwable $e)
        {
            error_log('BitBoard thread attachment cleanup failed: ' . $e->getMessage());
        }

        ModManager::Dispatch('thread.deleted', [
            'thread_id' => $threadID,
            'user_id' => SessionManager::UserId(),
        ]);
    }

    /**
     * Permanently delete a post. Likes and edit history cascade; notifications
     * and reports are removed explicitly.
     */
    public static function DeletePost(Database $db, int $postID): void
    {
        $post = $db->Query('SELECT thread_id FROM bit_posts WHERE id = ? LIMIT 1', $postID)->FetchArray();
        $threadID = (int) ($post['thread_id'] ?? 0);

        $db->BeginTransaction();

        try
        {
            NotificationController::DeleteForPost($db, $postID);
            ReportController::DeleteForPost($db, $postID);
            $db->Query('DELETE FROM bit_posts WHERE id = ?', $postID);

            $db->Commit();
        }
        catch (Throwable $e)
        {
            $db->RollBack();
            throw $e;
        }

        try
        {
            AttachmentController::DeleteForPost($db, $postID);
        }
        catch (Throwable $e)
        {
            error_log('BitBoard post attachment cleanup failed: ' . $e->getMessage());
        }

        ModManager::Dispatch('post.deleted', [
            'post_id' => $postID,
            'thread_id' => $threadID,
            'user_id' => SessionManager::UserId(),
        ]);
    }

    public static function GetThreadHistory(Database $db, int $threadID, int $limit = 20): array
    {
        return $db->Query('SELECT e.*, a.username, r.rank_format
            FROM bit_thread_edits AS e
            JOIN bit_accounts AS a ON a.id = e.user_id
            JOIN bit_ranks AS r ON r.id = a.rank_id
            WHERE e.thread_id = ?
            ORDER BY e.edited_at DESC, e.id DESC
            LIMIT ?', $threadID, $limit)->FetchAll();
    }

    public static function GetPostHistory(Database $db, int $postID, int $limit = 20): array
    {
        return $db->Query('SELECT e.*, a.username, r.rank_format
            FROM bit_post_edits AS e
            JOIN bit_accounts AS a ON a.id = e.user_id
            JOIN bit_ranks AS r ON r.id = a.rank_id
            WHERE e.post_id = ?
            ORDER BY e.edited_at DESC, e.id DESC
            LIMIT ?', $postID, $limit)->FetchAll();
    }

    public static function PostPageNumber(Database $db, array $post): int
    {
        $count = $db->Query('SELECT COUNT(*) AS post_position FROM bit_posts
            WHERE thread_id = ?
              AND (post_timestamp < ? OR (post_timestamp = ? AND id <= ?))',
            (int) $post['thread_id'],
            $post['post_timestamp'],
            $post['post_timestamp'],
            (int) $post['id']
        )->FetchArray();

        $position = (int) ($count['post_position'] ?? 1);

        return max(1, (int) ceil($position / PostController::POSTS_PER_PAGE));
    }
}

?>
