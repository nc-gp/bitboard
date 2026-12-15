<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\PageBase;
use App\Classes\Template;
use App\Classes\RelativeTime;
use App\Classes\AvatarUtils;
use App\Classes\Slug;
use App\Classes\State;
use App\Classes\Translator;
use App\Classes\UrlManager;
use App\Classes\UsernameUtils;
use App\Classes\Database;
use App\Classes\Mods\ModManager;

use App\Interfaces\PageInterface;

use App\Forum\Structs\CategoryStruct;
use App\Forum\Structs\ForumStruct;
use App\Forum\Structs\SubForumStruct;

use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\ContentController;
use App\Forum\Controllers\ForumController;

class IndexPage extends PageBase implements PageInterface
{
    private $lastAccount;
    private int $totalPosts;
    private int $totalThreads;
    private int $totalUsers;
    private int $onlineCount = 0;

    private string $cats = '';
    private string $onlineUsers = '';

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->forumDesc = $data->forum_description;
        $this->canonicalUrl = $this->serverPath;
        $this->ogTitle = $data->forum_name;
        $this->ogDescription = $data->forum_description;
    }

    private function FetchLastAccount()
    {
        $this->lastAccount = $this->database->Query('SELECT a.*, r.rank_format FROM bit_accounts AS a JOIN bit_ranks AS r ON a.rank_id = r.id WHERE a.is_system = 0 ORDER BY a.reg_date DESC LIMIT 1')->FetchArray();

        if (empty($this->lastAccount))
            return;

        $this->lastAccount['avatar'] = AvatarUtils::GetPath($this->lastAccount['avatar']);
        $this->lastAccount['formatted_username'] = UsernameUtils::Format($this->lastAccount['rank_format'], $this->lastAccount['username']);
    }

    private function FetchStats()
    {
        $stats = $this->database->Query('SELECT
            (SELECT COUNT(*) FROM bit_posts) AS total_posts,
            (SELECT COUNT(*) FROM bit_threads) AS total_threads,
            (SELECT COUNT(*) FROM bit_accounts WHERE is_system = 0) AS total_users')->FetchArray();

        $this->totalPosts = (int) $stats['total_posts'];
        $this->totalThreads = (int) $stats['total_threads'];
        $this->totalUsers = (int) $stats['total_users'];
    }

    private function FetchOnline(): void
    {
        $this->onlineCount = AccountController::CountOnline($this->database);

        if ($this->onlineCount <= 0)
            return;

        $online = AccountController::GetOnline($this->database, 0, 6);

        foreach ($online as $user)
        {
            $userTemplate = new Template('index', 'online_user');
            $userTemplate->AddEscapedEntry('{id}', $user['id']);
            $userTemplate->AddEntry('{avatar}', AvatarUtils::GetPath($user['avatar']));
            $userTemplate->AddEscapedEntry('{username_plain}', $user['username']);
            $userTemplate->AddEntry('{username}', UsernameUtils::Format($user['rank_format'], $user['username']));
            $userTemplate->Replace();

            $this->onlineUsers .= $userTemplate->template;
        }
    }

    private function FetchCategories()
    {
        $data = $this->database->Query('SELECT c.id AS category_id, c.category_name, c.category_icon, c.category_desc, c.category_position, f.id AS forum_id, f.forum_name, f.forum_icon, f.forum_desc, f.forum_position, f.is_locked AS forum_locked, f.category_id AS forum_catid, COUNT(DISTINCT t.id) AS thread_count, COUNT(p.id) AS post_count, s.id AS subforum_id, s.subforum_name, s.subforum_desc, s.is_locked AS subforum_locked, s.forum_id AS subforum_forumid FROM bit_categories AS c LEFT JOIN bit_forums AS f ON f.category_id = c.id LEFT JOIN bit_threads AS t ON t.forum_id = f.id LEFT JOIN bit_posts AS p ON p.thread_id = t.id LEFT JOIN bit_subforums AS s ON s.forum_id = f.id GROUP BY c.id, f.id, s.id ORDER BY c.category_position ASC, f.forum_position ASC')->FetchAll();

        $builded_data = array();
        $dCount = count($data);

        for ($i = 0; $i < $dCount; $i++) 
        {
            $d = $data[$i];

            if(!isset($builded_data[$d['category_id']]))
            {
                $categoryData = [
                    'id' => $d['category_id'],
                    'category_name' => $d['category_name'],
                    'category_icon' => $d['category_icon'],
                    'category_desc' => $d['category_desc'],
                    'category_position' => $d['category_position'],
                ];
                
                $category = new CategoryStruct($categoryData);
                $builded_data[$d['category_id']] = $category;
            }

            if($d['forum_id'] > 0 && $d['category_id'] == $d['forum_catid'] && !isset($builded_data[$d['category_id']]->forums[$d['forum_id']]))
            {
                $forumData = [
                    'id' => $d['forum_id'],
                    'forum_name' => $d['forum_name'],
                    'forum_icon' => $d['forum_icon'],
                    'forum_desc' => $d['forum_desc'],
                    'forum_position' => $d['forum_position'],
                    'is_locked' => $d['forum_locked'],
                    'thread_count' => $d['thread_count'],
                    'post_count' => $d['post_count'],
                ];

                $forum = new ForumStruct($forumData);
                $builded_data[$d['category_id']]->forums[$forum->id] = $forum;
            }

            if($d['subforum_id'] > 0 && $d['forum_id'] == $d['subforum_forumid'])
            {
                $subforumData = [
                    'id' => $d['subforum_id'],
                    'forum_id' => $d['forum_id'],
                    'subforum_name' => $d['subforum_name'],
                    'subforum_desc' => $d['subforum_desc'],
                    'is_locked' => $d['subforum_locked'],
                ];
                
                $subforum = new SubForumStruct($subforumData);
                $builded_data[$d['category_id']]->forums[$d['forum_id']]->subforums[$subforum->id] = $subforum;
            }
        }

        $forumIDs = [];
        foreach ($builded_data as $category)
        {
            foreach ($category->forums as $forum)
                $forumIDs[] = $forum->id;
        }

        $lastPosts = ForumController::GetLastPosts($this->database, $forumIDs);

        $lastPostTemplate = '';
        $categoryTemplate = '';
        $forumTemplate = '';
        $subforumTemplate = '';
        foreach ($builded_data as $category)
        {
            $categoryTemplate = new Template('index/forum', 'category');
            $forums = '';

            foreach($category->forums as $forum)
            {
                $subforums = '';
                $forumTemplate = new Template('index/forum', 'forum');

                foreach($forum->subforums as $subforum)
                {
                    $subforumTemplate = new Template('index/forum', 'subforum');
                    $subforumTemplate->AddEscapedEntry('{subforum_title}', $subforum->subforum_name);
                    $subforumTemplate->AddEscapedEntry('{subforum_id}', $subforum->id);
                    $subforumTemplate->Replace();

                    $subforums .= $subforumTemplate->template;
                }

                $lastPostTemplate = new Template('index/forum', 'forum_nolastpost');
                $lastPost = $lastPosts[(int) $forum->id] ?? [];

                if (!empty($lastPost))
                {
                    $lastPostTemplate = new Template('index/forum', 'forum_lastpost');
                    $lastPostTemplate->AddEscapedEntry('{user_id}', $lastPost['id']);
                    $lastPostTemplate->AddEntry('{avatar}', AvatarUtils::GetPath($lastPost['avatar']));
                    $lastPostTemplate->AddEscapedEntry('{thread_id}', $lastPost['thread_id']);
                    $lastPostTemplate->AddEscapedEntry('{thread_title}', $lastPost['thread_title']);
                    $lastPostPage = ContentController::PostPageNumber($this->database, [
                        'thread_id' => (int) $lastPost['thread_id'],
                        'post_timestamp' => $lastPost['post_timestamp'],
                        'id' => (int) $lastPost['post_id'],
                    ]);

                    $lastPostTemplate->AddEntry('{thread_url}', UrlManager::ThreadUrl(
                        (int) $lastPost['thread_id'],
                        Slug::FromTitle($lastPost['thread_title']),
                        $lastPostPage
                    ) . '#post-' . (int) $lastPost['post_id']);
                    $lastPostTemplate->AddEscapedEntry('{post_date}', RelativeTime::Convert($lastPost['post_timestamp']));
                    $lastPostTemplate->AddEntry('{username}', UsernameUtils::Format($lastPost['rank_format'], $lastPost['username']));
                    $lastPostTemplate->Replace();
                }

                $forumTemplate->AddEscapedEntry('{forum_id}', $forum->id);
                $forumTemplate->AddEscapedEntry('{forum_icon}', $forum->forum_icon);
                $forumTemplate->AddEscapedEntry('{forum_title}', $forum->forum_name);
                $forumTemplate->AddEscapedEntry('{forum_description}', $forum->forum_desc);
                $forumTemplate->AddEscapedEntry('{forum_posts}', $forum->post_count);
                $forumTemplate->AddEscapedEntry('{forum_threads}', $forum->thread_count);
                $forumTemplate->AddEntry('{subforums}', $subforums === '' ? '' : '<div class="bb-row-children">' . $subforums . '</div>');
                $forumTemplate->AddEntry('{forum_lastpost}', $lastPostTemplate->template);
                $forumTemplate->Replace();

                $forums .= $forumTemplate->template;
            }

            $categoryTemplate->AddEscapedEntry('{category_icon}', $category->category_icon);
            $categoryTemplate->AddEscapedEntry('{category_title}', $category->category_name);
            $categoryTemplate->AddEscapedEntry('{category_description}', $category->category_desc);
            $categoryTemplate->AddEntry('{forums}', $forums);
            $categoryTemplate->Replace();

            $this->cats .= $categoryTemplate->template;
        }
    }

    public function Do()
    {
        $this->FetchCategories();

        if ($this->cats === '')
            $this->cats = State::Empty(Translator::Get('index.no_categories'), Translator::Get('index.no_categories_desc'), 'category');

        $this->FetchLastAccount();
        $this->FetchStats();
        $this->FetchOnline();

        $lastRegistered = new Template('index/stats', empty($this->lastAccount) ? 'no_last_registered' : 'last_registered');

        if (!empty($this->lastAccount))
        {
            $lastRegistered->AddEscapedEntry('{id}', $this->lastAccount['id']);
            $lastRegistered->AddEntry('{avatar}', $this->lastAccount['avatar']);
            $lastRegistered->AddEntry('{username}', $this->lastAccount['formatted_username']);
            $lastRegistered->AddEscapedEntry('{regdate}', RelativeTime::Convert($this->lastAccount['reg_date']));
        }

        $lastRegistered->Replace();

        $statsTemplate = new Template('index', 'stats');
        $statsTemplate->AddEscapedEntry('{totalPosts}', $this->totalPosts);
        $statsTemplate->AddEscapedEntry('{totalThreads}', $this->totalThreads);
        $statsTemplate->AddEscapedEntry('{totalUsers}', $this->totalUsers);
        $statsTemplate->AddEntry('{lastRegistered}', $lastRegistered->template);
        $statsTemplate->Replace();

        $onlineUsers = $this->onlineUsers;
        if ($onlineUsers === '')
        {
            $emptyOnlineTemplate = new Template('index', 'online_empty');
            $onlineUsers = $emptyOnlineTemplate->template;
        }

        $onlineTemplate = new Template('index', 'online');
        $onlineTemplate->AddEscapedEntry('{online_count}', $this->onlineCount);
        $onlineTemplate->AddEntry('{online_users}', $onlineUsers);
        $onlineTemplate->Replace();

        $this->template = new Template('index', 'index');
        $this->template->AddEntry('{categories}', $this->cats);
        $this->template->AddEntry('{online}', $onlineTemplate->template);
        $this->template->AddEntry('{stats}', $statsTemplate->template);
        $this->template->AddEntry('{index_top}', (string) ModManager::ApplyFilter('index.top', ''));

        parent::RenderPage('index');
    }
}

?>