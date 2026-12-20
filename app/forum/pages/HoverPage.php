<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\AvatarUtils;
use App\Classes\Database;
use App\Classes\PageBase;
use App\Classes\RelativeTime;
use App\Classes\Response;
use App\Classes\Template;
use App\Classes\Text;
use App\Classes\Translator;
use App\Classes\UrlManager;
use App\Classes\UsernameUtils;
use App\Interfaces\PageInterface;

/**
 * Server-rendered HTML fragments for member hover cards.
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

    public function Do(): void
    {
        // The hover endpoint renders its fragment during construction.
    }
}
