<?php

declare(strict_types=1);

namespace App\Forum\Controllers;

use App\Classes\Database;

/**
 * Threads and posts written by one member.
 */
class MemberContentController
{
    private const THREAD_SOURCE = ' FROM bit_threads AS t
        JOIN bit_forums AS f ON f.id = t.forum_id
        LEFT JOIN bit_subforums AS s ON s.id = t.subforum_id
        WHERE t.user_id = ?';

    private const POST_SOURCE = ' FROM bit_posts AS p
        JOIN bit_threads AS t ON t.id = p.thread_id
        JOIN bit_forums AS f ON f.id = t.forum_id
        LEFT JOIN bit_subforums AS s ON s.id = t.subforum_id
        WHERE p.user_id = ?';

    private static function Visibility(bool $includeLocked): string
    {
        return $includeLocked ? '' : ' AND f.is_locked = 0 AND (s.id IS NULL OR s.is_locked = 0)';
    }

    public static function CountThreads(Database $db, int $userID, bool $includeLocked): int
    {
        $count = $db->Query('SELECT COUNT(*) AS total' . self::THREAD_SOURCE . self::Visibility($includeLocked), $userID)->FetchArray();

        return (int) ($count['total'] ?? 0);
    }

    public static function CountPosts(Database $db, int $userID, bool $includeLocked): int
    {
        $count = $db->Query('SELECT COUNT(*) AS total' . self::POST_SOURCE . self::Visibility($includeLocked), $userID)->FetchArray();

        return (int) ($count['total'] ?? 0);
    }

    public static function GetThreads(Database $db, int $userID, bool $includeLocked, int $offset, int $limit): array
    {
        return $db->Query('SELECT t.id, t.thread_title, t.thread_timestamp,
            COALESCE(s.subforum_name, f.forum_name) AS location,
            (SELECT COUNT(*) FROM bit_posts AS r WHERE r.thread_id = t.id) AS post_count'
            . self::THREAD_SOURCE . self::Visibility($includeLocked) . '
            ORDER BY t.thread_timestamp DESC, t.id DESC
            LIMIT ? OFFSET ?', $userID, $limit, $offset)->FetchAll();
    }

    /**
     * Each post also gets the page of its thread that shows it, as "thread_page".
     */
    public static function GetPosts(Database $db, int $userID, bool $includeLocked, int $offset, int $limit): array
    {
        $posts = $db->Query('SELECT p.id, p.post_content, p.post_timestamp,
            t.id AS thread_id, t.thread_title,
            COALESCE(s.subforum_name, f.forum_name) AS location,
            (SELECT COUNT(*) FROM bit_posts AS e
                WHERE e.thread_id = p.thread_id
                  AND (e.post_timestamp < p.post_timestamp
                    OR (e.post_timestamp = p.post_timestamp AND e.id <= p.id))) AS post_position'
            . self::POST_SOURCE . self::Visibility($includeLocked) . '
            ORDER BY p.post_timestamp DESC, p.id DESC
            LIMIT ? OFFSET ?', $userID, $limit, $offset)->FetchAll();

        foreach ($posts as &$post)
            $post['thread_page'] = max(1, (int) ceil((int) $post['post_position'] / PostController::POSTS_PER_PAGE));

        unset($post);

        return $posts;
    }
}
