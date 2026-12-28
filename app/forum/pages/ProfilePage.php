<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\AvatarUtils;
use App\Classes\Database;
use App\Classes\PageBase;
use App\Classes\PageNotFoundException;
use App\Classes\Permissions;
use App\Classes\RelativeTime;
use App\Classes\Router;
use App\Classes\SessionManager;
use App\Classes\Slug;
use App\Classes\State;
use App\Classes\Template;
use App\Classes\Text;
use App\Classes\Translator;
use App\Classes\UrlManager;
use App\Classes\UsernameUtils;

use App\Interfaces\PageInterface;

use App\Forum\Controllers\MemberContentController;
use App\Forum\Widgets\PaginationWidget;

class ProfilePage extends PageBase implements PageInterface
{
    private const RECENT_ITEMS = 5;
    private const ITEMS_PER_PAGE = 10;

    private int $profileID = 0;
    private array $profile = [];
    private string $profileUrl = '';

    /** Empty for the overview, "threads" or "posts" for a full list. */
    private string $view = '';
    private int $page = 1;
    private int $total = 0;

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->UrlHandler();
    }

    private function UrlHandler(): void
    {
        $parameters = $this->forumData->actionParameters;
        $this->view = (string) ($parameters[2] ?? '');

        if (!is_numeric($parameters[1] ?? null)
            || count($parameters) > 5
            || (count($parameters) > 2 && !in_array($this->view, ['threads', 'posts'], true)))
            throw new PageNotFoundException();

        $this->profileID = (int) $parameters[1];

        if ($this->profileID <= 0)
            throw new PageNotFoundException();

        $this->profile = $this->database->Query('SELECT a.*, r.rank_name, r.rank_format
            FROM bit_accounts AS a
            JOIN bit_ranks AS r ON r.id = a.rank_id
            WHERE a.id = ?', $this->profileID)->FetchArray();

        if (empty($this->profile))
            throw new PageNotFoundException();

        $counts = $this->database->Query('SELECT
            (SELECT COUNT(*) FROM bit_threads WHERE user_id = ?) AS thread_count,
            (SELECT COUNT(*) FROM bit_posts WHERE user_id = ?) AS post_count',
            $this->profileID,
            $this->profileID
        )->FetchArray();

        $this->profile['thread_count'] = (int) ($counts['thread_count'] ?? 0);
        $this->profile['post_count'] = (int) ($counts['post_count'] ?? 0);
        $this->forumDesc = Translator::Get('profile.page_title', ['user' => $this->profile['username']]);
        $this->profileUrl = $this->serverPath . 'profile/' . $this->profileID;
        $this->canonicalUrl = $this->profileUrl;
        $this->ogType = 'profile';
        $this->ogTitle = $this->profile['username'] . ' - ' . $this->forumName;
        $this->ogDescription = Translator::Get('profile.og_description', [
            'user' => $this->profile['username'],
            'forum' => $this->forumName,
        ]);
        $this->ogImage = AvatarUtils::GetPath($this->profile['avatar']);

        if ($this->view !== '')
            $this->OpenList($parameters);
    }

    private function OpenList(array $parameters): void
    {
        $listUrl = $this->profileUrl . '/' . $this->view . '/page/';
        $page = Router::PageNumber($parameters, 4);

        if ($page === null)
            UrlManager::Redirect($listUrl . '1');

        $this->total = $this->view === 'threads'
            ? MemberContentController::CountThreads($this->database, $this->profileID, $this->CanSeeLocked())
            : MemberContentController::CountPosts($this->database, $this->profileID, $this->CanSeeLocked());

        $totalPages = max(1, (int) ceil($this->total / self::ITEMS_PER_PAGE));

        if ($page > $totalPages)
            UrlManager::Redirect($listUrl . $totalPages);

        $this->page = $page;
        $this->canonicalUrl = $listUrl . $page;
        $this->forumDesc = Translator::Get('profile.' . $this->view . '_title', ['user' => $this->profile['username']]);
        $this->ogTitle = $this->forumDesc . ' - ' . $this->forumName;
    }

    private function CanSeeLocked(): bool
    {
        return SessionManager::HasPermission(Permissions::VIEWING_FORUM_LOCKED);
    }

    private function RenderThreads(int $offset, int $limit): string
    {
        $threads = MemberContentController::GetThreads($this->database, $this->profileID, $this->CanSeeLocked(), $offset, $limit);

        if (count($threads) <= 0)
            return State::Empty(Translator::Get('profile.no_threads'), Translator::Get('profile.no_threads_desc'), 'book');

        $html = '';
        foreach ($threads as $thread)
        {
            $template = new Template('profile', 'thread');
            $template->AddEscapedEntry('{thread_title}', $thread['thread_title']);
            $template->AddEntry('{thread_url}', UrlManager::ThreadUrl(
                (int) $thread['id'],
                Slug::FromTitle($thread['thread_title'])
            ));
            $template->AddEscapedEntry('{thread_date}', RelativeTime::Convert($thread['thread_timestamp']));
            $template->AddEscapedEntry('{post_count}', $thread['post_count']);
            $template->AddEscapedEntry('{location}', $thread['location']);
            $template->Replace();
            $html .= $template->template;
        }

        return $html;
    }

    private function RenderPosts(int $offset, int $limit): string
    {
        $posts = MemberContentController::GetPosts($this->database, $this->profileID, $this->CanSeeLocked(), $offset, $limit);

        if (count($posts) <= 0)
            return State::Empty(Translator::Get('profile.no_posts'), Translator::Get('profile.no_posts_desc'), 'message-2');

        $html = '';
        foreach ($posts as $post)
        {
            $template = new Template('profile', 'post');
            $template->AddEscapedEntry('{thread_title}', $post['thread_title']);
            $template->AddEntry('{post_url}', UrlManager::ThreadUrl(
                (int) $post['thread_id'],
                Slug::FromTitle($post['thread_title']),
                (int) $post['thread_page']
            ) . '#post-' . (int) $post['id']);
            $template->AddEscapedEntry('{post_excerpt}', Text::Excerpt($post['post_content'], 180));
            $template->AddEscapedEntry('{post_date}', RelativeTime::Convert($post['post_timestamp']));
            $template->AddEscapedEntry('{location}', $post['location']);
            $template->Replace();
            $html .= $template->template;
        }

        return $html;
    }

    private function RenderTabs(): string
    {
        $html = '';
        foreach (['' => 'overview', 'threads' => 'tab_threads', 'posts' => 'tab_posts'] as $view => $label)
        {
            $url = $this->profileUrl . ($view === '' ? '' : '/' . $view . '/page/1');
            $html .= '<a class="profile-tab" href="' . Template::Escape($url) . '"'
                . ($this->view === $view ? ' aria-current="page"' : '') . '>'
                . Template::Escape(Translator::Get('profile.' . $label)) . '</a>';
        }

        return $html;
    }

    private function RenderActivity(): string
    {
        if ($this->view === '')
        {
            $template = new Template('profile', 'overview');
            $template->AddEntry('{user_threads}', $this->RenderThreads(0, self::RECENT_ITEMS));
            $template->AddEntry('{user_posts}', $this->RenderPosts(0, self::RECENT_ITEMS));
            $template->Replace();

            return $template->template;
        }

        $offset = ($this->page - 1) * self::ITEMS_PER_PAGE;
        $pagination = '';

        if ($this->total > self::ITEMS_PER_PAGE)
        {
            $widget = new PaginationWidget(
                $this->page,
                $this->total,
                self::ITEMS_PER_PAGE,
                'profile/' . $this->profileID . '/' . $this->view . '/page/'
            );
            $pagination = $widget->Template->template;
        }

        $template = new Template('profile', 'list');
        $template->AddEntry('{icon}', $this->view === 'threads' ? 'book' : 'message-2');
        $template->AddEscapedEntry('{title}', Translator::Get('profile.all_' . $this->view));
        $template->AddEntry('{items}', $this->view === 'threads'
            ? $this->RenderThreads($offset, self::ITEMS_PER_PAGE)
            : $this->RenderPosts($offset, self::ITEMS_PER_PAGE));
        $template->AddEntry('{pagination}', $pagination);
        $template->Replace();

        return $template->template;
    }

    public function Do(): void
    {
        $online = RelativeTime::IsUserActive($this->profile['last_active']);

        $bio = trim((string) ($this->profile['bio'] ?? ''));
        $bioBlock = '';

        if ($bio !== '')
        {
            $bioTemplate = new Template('profile', 'bio');
            $bioTemplate->AddEscapedEntry('{bio}', $bio);
            $bioTemplate->Replace();
            $bioBlock = $bioTemplate->template;
        }

        $this->template = new Template('profile', 'profile');
        $this->template->AddEntry('{user_avatar}', AvatarUtils::GetPath($this->profile['avatar']));
        $this->template->AddEscapedEntry('{username_plain}', $this->profile['username']);
        $this->template->AddEntry('{user_name}', UsernameUtils::Format($this->profile['rank_format'], $this->profile['username']));
        $this->template->AddEscapedEntry('{user_rank}', $this->profile['rank_name']);
        $this->template->AddEscapedEntry('{user_reputation}', $this->profile['reputation']);
        $this->template->AddEscapedEntry('{thread_count}', $this->profile['thread_count']);
        $this->template->AddEscapedEntry('{post_count}', $this->profile['post_count']);
        $this->template->AddEscapedEntry('{online_class}', $online ? 'is-online' : 'is-offline');
        $this->template->AddEscapedEntry('{online_label}', Translator::Get($online ? 'members.online' : 'members.offline'));
        $this->template->AddEscapedEntry('{joined}', RelativeTime::Format($this->profile['reg_date'], false));
        $this->template->AddEscapedEntry('{last_seen}', RelativeTime::Convert($this->profile['last_active']));
        $this->template->AddEntry('{bio_block}', $bioBlock);
        $this->template->AddEntry('{profile_url}', $this->profileUrl);
        $this->template->AddEntry('{layout_class}', $this->view === '' ? '' : 'is-list');
        $this->template->AddEntry('{tabs}', $this->RenderTabs());
        $this->template->AddEntry('{activity}', $this->RenderActivity());

        parent::RenderPage('profile');
    }
}

?>
