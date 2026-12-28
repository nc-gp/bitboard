<?php

declare(strict_types=1);

namespace App\Forum\Controllers;

use App\Classes\Database;
use App\Classes\Mods\ModManager;
use App\Classes\Slug;
use App\Classes\UrlManager;

/**
 * Steps shared by direct posting and staff approval once the content is stored.
 */
class PublishController
{
    /**
     * Replace inline attachment tokens in stored content. A post ID of 0 means the thread itself.
     *
     * @param array<int, array{attachment_id:int,name?:string,mime?:string,size?:int}> $uploaded
     */
    public static function ResolveUploads(Database $db, int $threadID, int $postID, string $html, array $uploaded): string
    {
        $resolved = AttachmentController::ResolveInline($html, $uploaded);

        if ($resolved === $html)
            return $html;

        if ($postID > 0)
            $db->Query('UPDATE bit_posts SET post_content = ? WHERE id = ?', $resolved, $postID);
        else
            $db->Query('UPDATE bit_threads SET thread_content = ? WHERE id = ?', $resolved, $threadID);

        return $resolved;
    }

    /**
     * Tell mods, forum watchers, and mentioned members about a new thread.
     *
     * @return string The thread URL.
     */
    public static function AnnounceThread(
        Database $db,
        int $threadID,
        int $authorID,
        string $authorName,
        int $forumID,
        int $subforumID,
        string $forumName,
        string $subforumName,
        string $title,
        string $content,
        string $html
    ): string
    {
        $url = UrlManager::ThreadUrl($threadID, Slug::FromTitle($title), 1);

        ModManager::Dispatch('thread.created', [
            'thread_id' => $threadID,
            'user_id' => $authorID,
            'forum_id' => $forumID,
            'subforum_id' => $subforumID,
            'title' => $title,
            'content' => $html,
            'url' => $url,
        ]);

        ForumSubscriptionController::NotifyNewThread(
            $db,
            $forumID,
            $subforumID,
            $threadID,
            $title,
            $authorID,
            $authorName,
            $forumName,
            $subforumName,
            $url
        );

        MentionController::NotifyMentions($db, $authorID, $authorName, $content, $threadID, 0, $title, $url);

        return $url;
    }

    /**
     * Tell mods, mentioned members, and thread subscribers about a new reply.
     *
     * @return array{url:string,page:int}
     */
    public static function AnnounceReply(
        Database $db,
        int $postID,
        int $threadID,
        string $threadTitle,
        int $authorID,
        string $authorName,
        string $content,
        string $html
    ): array
    {
        $count = $db->Query('SELECT COUNT(*) AS post_count FROM bit_posts WHERE thread_id = ?', $threadID)->FetchArray();
        $page = max(1, (int) ceil(((int) ($count['post_count'] ?? 0)) / PostController::POSTS_PER_PAGE));
        $url = UrlManager::ThreadUrl($threadID, Slug::FromTitle($threadTitle), $page) . '#post-' . $postID;

        ModManager::Dispatch('post.created', [
            'post_id' => $postID,
            'thread_id' => $threadID,
            'user_id' => $authorID,
            'content' => $html,
            'url' => $url,
        ]);

        MentionController::NotifyMentions($db, $authorID, $authorName, $content, $threadID, $postID, $threadTitle, $url);
        SubscriptionController::NotifySubscribers($db, $threadID, $postID, $authorID, $authorName, $threadTitle, $url);

        return ['url' => $url, 'page' => $page];
    }
}
