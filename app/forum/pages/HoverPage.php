<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\AvatarUtils;
use App\Classes\Database;
use App\Classes\PageBase;
use App\Classes\Permissions;
use App\Classes\RelativeTime;
use App\Classes\Response;
use App\Classes\SessionManager;
use App\Classes\Slug;
use App\Classes\Template;
use App\Classes\Text;
use App\Classes\Translator;
use App\Classes\UrlManager;
use App\Classes\UsernameUtils;
use App\Interfaces\PageInterface;

/**
 * Server-rendered HTML fragments for member and thread hover cards.
 */
class HoverPage extends PageBase implements PageInterface
{
    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->Handle();
    }

    private function Handle(): void
    {
        header('X-Robots-Tag: noindex, nofollow');

        $parameters = is_array($this->forumData->actionParameters ?? null)
            ? $this->forumData->actionParameters
            : [];
        $type = isset($parameters[1]) && is_string($parameters[1]) ? $parameters[1] : '';
        $id = isset($parameters[2]) && is_string($parameters[2]) && ctype_digit($parameters[2])
            ? (int) $parameters[2]
            : 0;

        if ($id <= 0)
            Response::Text('Not found', 404);

        if ($type === 'member')
            $this->RenderMember($id);
        elseif ($type === 'thread')
            $this->RenderThread($id);

        Response::Text('Not found', 404);
    }

    private function RenderMember(int $id): void
    {
        $user = $this->database->Query('SELECT a.id, a.username, a.avatar, a.bio, a.reputation, a.reg_date,
                a.last_active, a.is_system, r.rank_name, r.rank_format
            FROM bit_accounts AS a
            JOIN bit_ranks AS r ON r.id = a.rank_id
            WHERE a.id = ?', $id)->FetchArray();

        if (empty($user) || (int) $user['is_system'] === 1)
            Response::Text('Not found', 404);

        $counts = $this->database->Query('SELECT
            (SELECT COUNT(*) FROM bit_threads WHERE user_id = ?) AS thread_count,
            (SELECT COUNT(*) FROM bit_posts WHERE user_id = ?) AS post_count',
            $id,
            $id
        )->FetchArray();

        $lastActive = (string) ($user['last_active'] ?? '');
        $online = $lastActive !== '' && RelativeTime::IsUserActive($lastActive);
        $bio = Text::Excerpt((string) ($user['bio'] ?? ''), 160);

        $template = new Template('hover', 'member');
        $template->AddEntry('{profile_url}', UrlManager::GetPath() . 'profile/' . $id);
        $template->AddEntry('{avatar}', AvatarUtils::GetPath($user['avatar']));
        $template->AddEntry('{user_name}', UsernameUtils::Format((string) $user['rank_format'], (string) $user['username']));
        $template->AddEscapedEntry('{rank}', $user['rank_name']);
        $template->AddEscapedEntry('{post_count}', (int) ($counts['post_count'] ?? 0));
        $template->AddEscapedEntry('{thread_count}', (int) ($counts['thread_count'] ?? 0));
        $template->AddEscapedEntry('{reputation}', $user['reputation']);
        $template->AddEntry('{online_class}', $online ? 'is-online' : 'is-offline');
        $template->AddEscapedEntry('{presence_label}', Translator::Get($online ? 'members.online' : 'members.offline'));
        $template->AddEntry('{bio_block}', $bio !== ''
            ? '<p class="bb-hover-bio">' . Template::Escape($bio) . '</p>'
            : '');
        $template->AddEscapedEntry('{joined}', RelativeTime::Format($user['reg_date'], false));
        $template->AddEscapedEntry('{last_seen}', $lastActive !== '' ? RelativeTime::Convert($lastActive) : '');
        $template->Replace();

        Response::Text($template->template, 200, 'text/html; charset=UTF-8');
    }

    private function RenderThread(int $id): void
    {
        $thread = $this->database->Query('SELECT t.id, t.thread_title, t.thread_content, t.thread_timestamp,
                t.user_id AS author_id, u.username AS author_name, u.avatar AS author_avatar,
                r.rank_format AS author_rank_format, f.forum_name, f.is_locked AS forum_locked,
                sf.subforum_name, sf.is_locked AS subforum_locked
            FROM bit_threads AS t
            JOIN bit_accounts AS u ON u.id = t.user_id
            JOIN bit_ranks AS r ON r.id = u.rank_id
            JOIN bit_forums AS f ON f.id = t.forum_id
            LEFT JOIN bit_subforums AS sf ON sf.id = t.subforum_id
            WHERE t.id = ?', $id)->FetchArray();

        if (empty($thread))
            Response::Text('Not found', 404);

        $locked = (int) $thread['forum_locked'] === 1 || (int) ($thread['subforum_locked'] ?? 0) === 1;
        if ($locked && !SessionManager::HasPermission(Permissions::VIEWING_FORUM_LOCKED))
            Response::Text('Not found', 404);

        $postCount = $this->database->Query(
            'SELECT COUNT(*) AS post_count FROM bit_posts WHERE thread_id = ?',
            $id
        )->FetchArray();

        $location = (string) ($thread['forum_name'] ?? '');
        if (!empty($thread['subforum_name']))
            $location .= ' / ' . $thread['subforum_name'];

        $template = new Template('hover', 'thread');
        $template->AddEntry('{thread_url}', UrlManager::ThreadUrl(
            (int) $thread['id'],
            Slug::FromTitle((string) $thread['thread_title'])
        ));
        $template->AddEscapedEntry('{thread_title}', $thread['thread_title']);
        $template->AddEntry('{excerpt}', Template::Escape(Text::Excerpt((string) $thread['thread_content'], 180)));
        $template->AddEscapedEntry('{location}', $location);
        $template->AddEscapedEntry('{date}', RelativeTime::Convert($thread['thread_timestamp']));
        $template->AddEscapedEntry('{replies}', (int) ($postCount['post_count'] ?? 0));
        $template->AddEntry('{author_url}', UrlManager::GetPath() . 'profile/' . (int) $thread['author_id']);
        $template->AddEntry('{author_name}', UsernameUtils::Format(
            (string) $thread['author_rank_format'],
            (string) $thread['author_name']
        ));
        $template->AddEntry('{author_avatar}', AvatarUtils::GetPath($thread['author_avatar']));
        $template->Replace();

        Response::Text($template->template, 200, 'text/html; charset=UTF-8');
    }

    public function Do(): void
    {
        // The hover endpoint renders its fragment during construction.
    }
}
