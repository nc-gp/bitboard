<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\AvatarUtils;
use App\Classes\AdminPath;
use App\Classes\ForbiddenException;
use App\Classes\PageBase;
use App\Classes\Database;
use App\Classes\Permissions;
use App\Classes\Mods\ModManager;
use App\Classes\RelativeTime;
use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\Slug;
use App\Classes\State;
use App\Classes\UrlManager;
use App\Classes\UsernameUtils;
use App\Interfaces\PageInterface;
use App\Classes\Template;
use App\Classes\Timezone;
use App\Classes\Translator;
use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\AttachmentController;
use App\Forum\Controllers\AuditController;
use App\Forum\Controllers\BanController;
use App\Forum\Controllers\CategoryController;
use App\Forum\Controllers\ForumController;
use App\Forum\Controllers\MailController;
use App\Forum\Controllers\ModController;
use App\Forum\Controllers\RankController;
use App\Forum\Controllers\RegistrationController;
use App\Forum\Controllers\SubForumController;
use App\Forum\Controllers\ThemeController;

use App\Forum\Widgets\NotifyWidget;
use App\Forum\Widgets\PaginationWidget;

use Throwable;

class AdminPage extends PageBase implements PageInterface
{
    private $content = '';
    private string $error = '';
    private string $adminPath = 'admin';

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);

        $this->adminPath = AdminPath::FromSettings($this->forumData);
        Template::SetAdminUrl($this->serverPath . $this->adminPath);

        // The admin panel has its own required interface theme. It is separate
        // from front-end themes and is not listed by the theme manager.
        Template::SetTheme('_admin');

        $this->UrlHandler();
        $this->forumDesc = 'Admin panel';
    }

    /**
     * Build a URL under the configured admin segment.
     */
    private function AdminUrl(string $suffix = ''): string
    {
        if ($suffix === '')
            return $this->serverPath . $this->adminPath;

        if (str_starts_with($suffix, '?'))
            return $this->serverPath . $this->adminPath . $suffix;

        return $this->serverPath . $this->adminPath . '/' . ltrim($suffix, '/');
    }

    private function CheckError()
    {
        if(!isset($_SESSION['bb-info-settings']) || !is_array($_SESSION['bb-info-settings']))
            return;

        $message = $_SESSION['bb-info-settings']['msg'] ?? '';
        $rgb = $_SESSION['bb-info-settings']['rgb'] ?? '255, 53, 53';
        $errorTemplate = new NotifyWidget($message, $rgb);
        $this->error = $errorTemplate->template;

        SessionManager::RemoveInformation('settings');
    }

    private function UrlHandler()
    {
        if(!SessionManager::IsLogged() || !SessionManager::HasPermission(Permissions::ADMIN_PANEL_ACCESS))
            UrlManager::Redirect($this->serverPath);

        $option = isset($this->forumData->actionParameters[1]) && is_string($this->forumData->actionParameters[1])
            ? $this->forumData->actionParameters[1]
            : '';

        if ($option === ModManager::ADMIN_NAMESPACE)
        {
            $this->HandleModAdminRequest();
            return;
        }

        if (in_array($option, ['settings', 'categories', 'forums', 'prefixes', 'themes'], true)
            && !SessionManager::HasPermission(Permissions::MANAGING_SETTINGS))
            UrlManager::Redirect($this->AdminUrl());

        if ($option === 'ranks' && !SessionManager::HasPermission(Permissions::MANAGING_ROLES))
            UrlManager::Redirect($this->AdminUrl());

        if ($option === 'users' && !SessionManager::HasPermission(Permissions::MANAGING_USERS))
            UrlManager::Redirect($this->AdminUrl());

        if ($option === 'bans' && !SessionManager::HasPermission(Permissions::MANAGING_USERS))
            UrlManager::Redirect($this->AdminUrl());

        if ($option === 'audit' && !SessionManager::HasPermission(Permissions::VIEWING_AUDIT_LOG))
            UrlManager::Redirect($this->AdminUrl());

        if ($option === 'audit' && ($this->forumData->actionParameters[2] ?? '') === 'export')
            $this->ExportAudit();

        if ($option === 'mods' && !SessionManager::HasPermission(Permissions::MANAGING_MODS))
            UrlManager::Redirect($this->AdminUrl());

        if ($option === 'themes')
            $this->HandleThemeRequest();

        if ($option === 'mods')
            $this->HandleModRequest();

        try
        {
            $this->content = $this->BuildPageContent($option);
        }
        catch (Throwable $e)
        {
            error_log('BitBoard admin page build failed: ' . $e->getMessage());
            $this->content = State::Error(
                Translator::Get('admin.errors.page_failed_title'),
                Translator::Get('admin.errors.page_failed_message'),
                'alert-triangle',
                'admin-page-state'
            );
        }
    }

    /**
     * Dispatch an admin page registered by a mod.
     */
    private function HandleModAdminRequest(): void
    {
        $parameters = is_array($this->forumData->actionParameters) ? $this->forumData->actionParameters : [];
        $slug = isset($parameters[2]) && is_string($parameters[2]) ? $parameters[2] : '';
        $segments = array_slice($parameters, 3);
        $path = implode('/', array_map(
            static fn (mixed $segment): string => is_string($segment) ? $segment : '',
            $segments
        ));

        try
        {
            $content = ModManager::DispatchAdminRoute(
                $slug,
                $path,
                $this->database,
                $this->forumData,
                $this->adminPath
            );

            if ($content === null)
            {
                $this->content = State::Error(
                    Translator::Get('admin.errors.mod_page_not_found'),
                    Translator::Get('admin.errors.mod_page_not_found_message'),
                    'alert-triangle',
                    'admin-page-state'
                );
                return;
            }

            $this->content = $content;
        }
        catch (ForbiddenException $e)
        {
            $this->content = State::Error(
                Translator::Get('admin.errors.mod_page_forbidden'),
                Translator::Get('admin.errors.mod_page_forbidden_message'),
                'lock',
                'admin-page-state'
            );
        }
        catch (Throwable $e)
        {
            error_log('BitBoard mod admin page failed: ' . $e->getMessage());
            $this->content = State::Error(
                Translator::Get('admin.errors.page_failed_title'),
                Translator::Get('admin.errors.page_failed_message'),
                'alert-triangle',
                'admin-page-state'
            );
        }
    }

    /**
     * Build the requested admin page content.
     */
    private function BuildPageContent(string $option): string
    {
        $content = '';

        switch($option)
        {
            case 'settings':
            {
                $content = $this->BuildSettings();
                break;
            }
            case 'prefixes':
            {
                $prefixes = new Template('admin/main/prefixes', 'empty');
                $prefixes = $prefixes->template;
                $data = $this->database->Query('SELECT * FROM bit_prefixes WHERE id > 2')->FetchAll();

                if(!empty($data))
                {
                    $prefixes = '';
                    $prefix = '';
                    foreach ($data as $prefix_data) 
                    {
                        $prefix = new Template('admin/main/prefixes', 'prefix');
                        $prefix->AddEscapedEntry('{prefix_name}', $prefix_data['prefix_name']);
                        $prefix->AddEscapedEntry('{prefix_class}', $prefix_data['prefix_class']);
                        $prefix->AddEscapedEntry('{prefix_id}', $prefix_data['id']);
                        $prefix->Replace();
                        $prefixes .= $prefix->template;
                    }
                }

                $content = new Template('admin/main', 'prefixes');
                $content->AddEntry('{prefixes}', $prefixes);
                $content->Replace();
                break;
            }
            case 'categories':
            {
                if (Request::IsPost())
                    $this->HandleCategorySubmission();

                $content = $this->BuildCategories();
                break;
            }
            case 'forums':
            {
                if (Request::IsPost())
                    $this->HandleForumSubmission();

                $content = $this->BuildForums();
                break;
            }
            case 'ranks':
            {
                if (Request::IsPost())
                    $this->HandleRankSubmission();

                $content = $this->BuildRanks();
                break;
            }
            case 'users':
            {
                if (Request::IsPost())
                    $this->HandleUserSubmission();

                $content = $this->BuildUsers();
                break;
            }
            case 'bans':
            {
                if (Request::IsPost())
                    $this->HandleBanSubmission();

                $content = $this->BuildBans();
                break;
            }
            case 'audit':
            {
                if (Request::IsPost())
                    $this->HandleAuditSubmission();

                $content = $this->BuildAudit();
                break;
            }
            case 'themes':
            {
                $content = $this->BuildThemes();
                break;
            }
            case 'mods':
            {
                $content = $this->BuildMods();
                break;
            }
            default:
            {
                $content = $this->BuildDashboard();
                break;
            }
        }

        if ($content instanceof Template)
            $content = $content->template;

        return (string) $content;
    }

    private function AdminError(string $message): void
    {
        $this->error = (new NotifyWidget($message, '255, 53, 53'))->template;
    }

    private function HandleCategorySubmission(): void
    {
        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
        {
            $this->AdminError(Translator::Get('admin.errors.invalid_request'));
            return;
        }

        $action = Request::Post('action');
        $categoryID = $this->PostedID('category_id');

        try
        {
            if ($action === 'delete')
            {
                $category = $categoryID > 0 ? CategoryController::GetByID($this->database, $categoryID) : [];

                if (empty($category))
                {
                    $this->AdminError(Translator::Get('admin.errors.category_not_found'));
                    return;
                }

                if (CategoryController::CountForums($this->database, $categoryID) > 0)
                {
                    $this->AdminError(Translator::Get('admin.errors.category_not_empty'));
                    return;
                }

                CategoryController::Delete($this->database, $categoryID);
                AuditController::Log(
                    $this->database,
                    'category.delete',
                    Translator::Get('audit_log.category_deleted', ['name' => $category['category_name']]),
                    'category',
                    $categoryID
                );
                UrlManager::Redirect($this->AdminUrl('categories'));
            }

            if ($action !== 'create' && $action !== 'edit')
            {
                $this->AdminError(Translator::Get('admin.errors.invalid_category_action'));
                return;
            }

            $name = $this->PostedString('category_name');
            $description = $this->PostedString('category_desc');
            $icon = $this->PostedString('category_icon');
            $position = $this->PostedID('category_position');

            if (mb_strlen($name) < 1 || mb_strlen($name) > 128)
            {
                $this->AdminError(Translator::Get('admin.errors.category_name_length'));
                return;
            }

            if (mb_strlen($description) > 256)
            {
                $this->AdminError(Translator::Get('admin.errors.category_desc_length'));
                return;
            }

            if ($icon !== '' && !preg_match('/^[a-z0-9-]{1,64}$/i', $icon))
            {
                $this->AdminError(Translator::Get('admin.errors.icon_category_invalid'));
                return;
            }

            if ($action === 'edit')
            {
                $category = $categoryID > 0 ? CategoryController::GetByID($this->database, $categoryID) : [];

                if (empty($category))
                {
                    $this->AdminError(Translator::Get('admin.errors.category_not_found'));
                    return;
                }

                CategoryController::Update($this->database, $categoryID, $name, $description, $icon, $position);
                AuditController::Log(
                    $this->database,
                    'category.update',
                    Translator::Get('audit_log.category_updated', ['name' => $name]),
                    'category',
                    $categoryID
                );
            }
            else
            {
                CategoryController::Create($this->database, $name, $description, $icon, $position);
                AuditController::Log(
                    $this->database,
                    'category.create',
                    Translator::Get('audit_log.category_created', ['name' => $name]),
                    'category',
                    (int) $this->database->LastInsertID()
                );
            }

            UrlManager::Redirect($this->AdminUrl('categories'));
        }
        catch (Throwable $e)
        {
            error_log('BitBoard category update failed: ' . $e->getMessage());
            $this->AdminError(Translator::Get('admin.errors.save_category_failed'));
        }
    }

    private function BuildCategories(): string
    {
        $categories = CategoryController::GetAll($this->database);
        $counts = CategoryController::GetForumCounts($this->database);
        $rows = '';

        foreach ($categories as $category)
        {
            $icon = (string) $category['category_icon'];
            $preview = $this->BuildIcon($icon !== '' ? $icon : 'category');

            $row = new Template('admin/main/categories', 'category');
            $row->AddEscapedEntry('{category_id}', $category['id']);
            $row->AddEscapedEntry('{category_name}', $category['category_name']);
            $row->AddEscapedEntry('{category_desc}', $category['category_desc']);
            $row->AddEscapedEntry('{category_icon}', $category['category_icon']);
            $row->AddEscapedEntry('{category_position}', $category['category_position']);
            $row->AddEscapedEntry('{forum_count}', $counts[(int) $category['id']] ?? 0);
            $row->AddEntry('{icon_preview}', $preview);
            $row->Replace();
            $rows .= $row->template;
        }

        if ($rows === '')
        {
            $empty = new Template('admin/main/categories', 'empty');
            $rows = $empty->template;
        }

        $content = new Template('admin/main', 'categories');
        $content->AddEscapedEntry('{next_position}', CategoryController::NextPosition($this->database));
        $content->AddEntry('{categories}', $rows);
        $content->Replace();

        return $content->template;
    }

    private function PostedID(string $field): int
    {
        return Request::PostInt($field, 0) ?? 0;
    }

    private function PostedString(string $field): string
    {
        return Request::Post($field);
    }

    private function HandleForumSubmission(): void
    {
        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
        {
            $this->AdminError(Translator::Get('admin.errors.invalid_request'));
            return;
        }

        $entity = $this->PostedString('entity');
        $action = $this->PostedString('action');

        if (!in_array($entity, ['forum', 'subforum'], true) || !in_array($action, ['create', 'edit', 'delete'], true))
        {
            $this->AdminError(Translator::Get('admin.errors.invalid_forum_action'));
            return;
        }

        try
        {
            if ($entity === 'forum')
                $this->HandleForumAction($action);
            else
                $this->HandleSubforumAction($action);
        }
        catch (Throwable $e)
        {
            error_log('BitBoard forum update failed: ' . $e->getMessage());
            $this->AdminError(Translator::Get('admin.errors.save_forum_failed'));
        }
    }

    private function HandleForumAction(string $action): void
    {
        $forumID = $this->PostedID('forum_id');

        if ($action === 'delete')
        {
            $forum = $forumID > 0 ? ForumController::GetByID($this->database, $forumID) : [];

            if (empty($forum))
            {
                $this->AdminError(Translator::Get('admin.errors.forum_not_found'));
                return;
            }

            if (ForumController::CountThreads($this->database, $forumID) > 0)
            {
                $this->AdminError(Translator::Get('admin.errors.forum_not_empty'));
                return;
            }

            ForumController::Delete($this->database, $forumID);
            AuditController::Log(
                $this->database,
                'forum.delete',
                Translator::Get('audit_log.forum_deleted', ['name' => $forum['forum_name']]),
                'forum',
                $forumID
            );
            UrlManager::Redirect($this->AdminUrl('forums'));
        }

        $categoryID = $this->PostedID('category_id');
        $name = $this->PostedString('forum_name');
        $description = $this->PostedString('forum_desc');
        $icon = $this->PostedString('forum_icon');
        $position = $this->PostedID('forum_position');
        $isLocked = Request::HasPost('is_locked');

        if (mb_strlen($name) < 1 || mb_strlen($name) > 128)
        {
            $this->AdminError(Translator::Get('admin.errors.forum_name_length'));
            return;
        }

        if (mb_strlen($description) > 1024)
        {
            $this->AdminError(Translator::Get('admin.errors.forum_desc_length'));
            return;
        }

        if ($position > 999999)
        {
            $this->AdminError(Translator::Get('admin.errors.forum_position_range'));
            return;
        }

        if ($icon !== '' && !preg_match('/^[a-z0-9-]{1,64}$/i', $icon))
        {
            $this->AdminError(Translator::Get('admin.errors.icon_forum_invalid'));
            return;
        }

        if ($categoryID <= 0 || empty(CategoryController::GetByID($this->database, $categoryID)))
        {
            $this->AdminError(Translator::Get('admin.errors.forum_category_invalid'));
            return;
        }

        if ($action === 'edit')
        {
            $forum = $forumID > 0 ? ForumController::GetByID($this->database, $forumID) : [];

            if (empty($forum))
            {
                $this->AdminError(Translator::Get('admin.errors.forum_not_found'));
                return;
            }

            ForumController::Update($this->database, $forumID, $categoryID, $name, $description, $icon, $position, $isLocked);
            AuditController::Log(
                $this->database,
                'forum.update',
                Translator::Get('audit_log.forum_updated', ['name' => $name]),
                'forum',
                $forumID
            );
        }
        else
        {
            ForumController::Create($this->database, $categoryID, $name, $description, $icon, $position, $isLocked);
            AuditController::Log(
                $this->database,
                'forum.create',
                Translator::Get('audit_log.forum_created', ['name' => $name]),
                'forum',
                (int) $this->database->LastInsertID()
            );
        }

        UrlManager::Redirect($this->AdminUrl('forums'));
    }

    private function HandleSubforumAction(string $action): void
    {
        $subforumID = $this->PostedID('subforum_id');

        if ($action === 'delete')
        {
            $subforum = $subforumID > 0 ? SubForumController::GetByID($this->database, $subforumID) : [];

            if (empty($subforum))
            {
                $this->AdminError(Translator::Get('admin.errors.subforum_not_found'));
                return;
            }

            if (SubForumController::CountThreads($this->database, $subforumID) > 0)
            {
                $this->AdminError(Translator::Get('admin.errors.subforum_not_empty'));
                return;
            }

            SubForumController::Delete($this->database, $subforumID);
            AuditController::Log(
                $this->database,
                'subforum.delete',
                Translator::Get('audit_log.subforum_deleted', ['name' => $subforum['subforum_name']]),
                'subforum',
                $subforumID
            );
            UrlManager::Redirect($this->AdminUrl('forums'));
        }

        $name = $this->PostedString('subforum_name');
        $description = $this->PostedString('subforum_desc');
        $isLocked = Request::HasPost('is_locked');

        if (mb_strlen($name) < 1 || mb_strlen($name) > 128)
        {
            $this->AdminError(Translator::Get('admin.errors.subforum_name_length'));
            return;
        }

        if (mb_strlen($description) > 256)
        {
            $this->AdminError(Translator::Get('admin.errors.subforum_desc_length'));
            return;
        }

        if ($action === 'edit')
        {
            $subforum = $subforumID > 0 ? SubForumController::GetByID($this->database, $subforumID) : [];

            if (empty($subforum))
            {
                $this->AdminError(Translator::Get('admin.errors.subforum_not_found'));
                return;
            }

            SubForumController::Update($this->database, $subforumID, $name, $description, $isLocked);
            AuditController::Log(
                $this->database,
                'subforum.update',
                Translator::Get('audit_log.subforum_updated', ['name' => $name]),
                'subforum',
                $subforumID
            );
        }
        else
        {
            $forumID = $this->PostedID('forum_id');
            $forum = $forumID > 0 ? ForumController::GetByID($this->database, $forumID) : [];

            if (empty($forum))
            {
                $this->AdminError(Translator::Get('admin.errors.subforum_forum_invalid'));
                return;
            }

            SubForumController::Create($this->database, $forumID, $name, $description, $isLocked);
            AuditController::Log(
                $this->database,
                'subforum.create',
                Translator::Get('audit_log.subforum_created', ['name' => $name, 'forum' => $forum['forum_name']]),
                'subforum',
                (int) $this->database->LastInsertID()
            );
        }

        UrlManager::Redirect($this->AdminUrl('forums'));
    }

    private function BuildCategoryOptions(array $categories, int $selectedID): string
    {
        $options = '';

        foreach ($categories as $category)
        {
            $categoryID = (int) $category['id'];
            $options .= $this->BuildOption((string) $categoryID, $category['category_name'], $categoryID === $selectedID);
        }

        return $options;
    }

    private function CountLabel(int $count, string $singular): string
    {
        $key = match ($singular) {
            'thread' => 'admin.counts.threads',
            'subforum' => 'admin.counts.subforums',
            'user' => 'admin.counts.users',
            'permission' => 'admin.counts.permissions',
            'post' => 'admin.counts.posts',
            'member' => 'admin.counts.members',
            'ban record' => 'admin.counts.ban_records',
            'entry' => 'admin.counts.entries',
            default => '',
        };

        if ($key !== '')
            return Translator::Choice($key, $count);

        return $count . ' ' . $singular . ($count === 1 ? '' : 's');
    }

    private function BuildSubforumRow(array $subforum): string
    {
        $row = new Template('admin/main/forums', 'subforum');
        $row->AddEscapedEntry('{subforum_id}', $subforum['id']);
        $row->AddEscapedEntry('{subforum_name}', $subforum['subforum_name']);
        $row->AddEscapedEntry('{subforum_desc}', $subforum['subforum_desc']);
        $row->AddEntry('{locked_checked}', (int) $subforum['is_locked'] === 1 ? 'checked' : '');
        $row->Replace();

        return $row->template;
    }

    private function BuildForumRow(array $forum, array $subforums, array $categories): string
    {
        $icon = trim((string) $forum['forum_icon']);
        $iconName = $icon !== '' ? $icon : 'messages';
        $isLocked = (int) $forum['is_locked'] === 1;

        $subforumRows = '';
        foreach ($subforums as $subforum)
            $subforumRows .= $this->BuildSubforumRow($subforum);

        $create = new Template('admin/main/forums', 'subforum_create');
        $create->AddEscapedEntry('{forum_id}', $forum['id']);
        $create->Replace();

        $row = new Template('admin/main/forums', 'forum');
        $row->AddEscapedEntry('{forum_id}', $forum['id']);
        $row->AddEscapedEntry('{forum_name}', $forum['forum_name']);
        $row->AddEscapedEntry('{forum_desc}', $forum['forum_desc']);
        $row->AddEscapedEntry('{forum_icon}', $forum['forum_icon']);
        $row->AddEscapedEntry('{forum_position}', $forum['forum_position']);
        $row->AddEscapedEntry('{thread_label}', (int) $forum['thread_count'] . ' ' . Translator::Choice('admin.forums.threads', (int) $forum['thread_count']));
        $row->AddEscapedEntry('{subforum_label}', (int) $forum['subforum_count'] . ' ' . Translator::Choice('admin.forums.subforum_count', (int) $forum['subforum_count']));
        $row->AddEntry('{icon_preview}', $this->BuildIcon($iconName));
        $row->AddEntry('{locked_badge}', $isLocked ? $this->BuildBadge('admin-forum-locked', Translator::Get('admin.common.locked')) : '');
        $row->AddEntry('{locked_checked}', $isLocked ? 'checked' : '');
        $row->AddEntry('{category_options}', $this->BuildCategoryOptions($categories, (int) $forum['category_id']));
        $row->AddEntry('{subforums}', $subforumRows);
        $row->AddEntry('{subforum_create}', $create->template);
        $row->Replace();

        return $row->template;
    }

    private function BuildForums(): string
    {
        $categories = CategoryController::GetAll($this->database);
        $forums = ForumController::GetAll($this->database);
        $subforums = SubForumController::GetAll($this->database);

        $subforumsByForum = [];
        foreach ($subforums as $subforum)
            $subforumsByForum[(int) $subforum['forum_id']][] = $subforum;

        $forumsByCategory = [];
        foreach ($forums as $forum)
            $forumsByCategory[(int) $forum['category_id']][] = $forum;

        if (empty($categories))
        {
            $create = (new Template('admin/main/forums', 'no_categories'))->template;
        }
        else
        {
            $create = new Template('admin/main/forums', 'create');
            $create->AddEntry('{category_options}', $this->BuildCategoryOptions($categories, (int) $categories[0]['id']));
            $create->Replace();
            $create = $create->template;
        }

        $emptyForumRow = (new Template('admin/main/forums', 'empty'))->template;
        $groups = '';

        foreach ($categories as $category)
        {
            $categoryID = (int) $category['id'];
            $icon = trim((string) $category['category_icon']);

            if ($icon === '')
                $icon = 'category';

            $rows = '';
            foreach ($forumsByCategory[$categoryID] ?? [] as $forum)
                $rows .= $this->BuildForumRow($forum, $subforumsByForum[(int) $forum['id']] ?? [], $categories);

            $group = new Template('admin/main/forums', 'group');
            $group->AddEscapedEntry('{category_icon}', $icon);
            $group->AddEscapedEntry('{category_name}', $category['category_name']);
            $group->AddEntry('{forums}', $rows !== '' ? $rows : $emptyForumRow);
            $group->Replace();
            $groups .= $group->template;
        }

        $content = new Template('admin/main', 'forums');
        $content->AddEntry('{create_forum}', $create);
        $content->AddEntry('{groups}', $groups);
        $content->Replace();

        return $content->template;
    }

    private function ActorAuthority(): array
    {
        $rank = RankController::GetByID($this->database, (int) SessionManager::UserValue('rank_id', 0));
        $position = (int) ($rank['rank_position'] ?? 0);
        $maximum = RankController::MaxPosition($this->database);

        return [$position, $position >= $maximum];
    }

    private function CanManageRankPosition(int $actorPosition, int $targetPosition, bool $actorIsTop): bool
    {
        return $targetPosition < $actorPosition || ($actorIsTop && $targetPosition <= $actorPosition);
    }

    private function CanManageUserPosition(int $actorPosition, int $targetPosition): bool
    {
        return $targetPosition <= $actorPosition;
    }

    private function PostedPermissions(): int
    {
        $valid = [];
        foreach (Permissions::GROUPS as $permissions)
            foreach (array_keys($permissions) as $permission)
                $valid[$permission] = true;

        $flags = 0;

        $permissions = Request::PostArray('permissions');

        if (!empty($permissions))
        {
            foreach ($permissions as $value)
            {
                if (!is_string($value) || !ctype_digit($value))
                    continue;

                $permission = (int) $value;
                if (isset($valid[$permission]))
                    $flags |= $permission;
            }
        }

        return $flags;
    }

    private function BuildPermissionMatrix(int $flags, string $prefix, bool $disabled = false): string
    {
        $groups = '';

        foreach (Permissions::GROUPS as $group => $permissions)
        {
            $items = '';
            $groupKey = match ($group) {
                'Forum access' => 'forum_access',
                'Posting and editing' => 'posting',
                'Moderation' => 'moderation',
                'Administration' => 'administration',
                default => '',
            };
            $groupLabel = $groupKey !== '' ? Translator::Get('admin.permission_groups.' . $groupKey) : $group;

            foreach ($permissions as $permission => $label)
            {
                $id = $prefix . '-' . $permission;
                $item = new Template('admin/main/ranks', 'permission');
                $item->AddEscapedEntry('{id}', $id);
                $item->AddEscapedEntry('{value}', (int) $permission);
                $item->AddEscapedEntry('{label}', Translator::Get('admin.permissions.' . (int) $permission));
                $item->AddEntry('{checked}', (($flags & (int) $permission) !== 0) ? ' checked' : '');
                $item->AddEntry('{disabled}', $disabled ? ' disabled' : '');
                $item->Replace();
                $items .= $item->template;
            }

            $groupTemplate = new Template('admin/main/ranks', 'permission_group');
            $groupTemplate->AddEscapedEntry('{group}', $groupLabel);
            $groupTemplate->AddEntry('{permissions}', $items);
            $groupTemplate->Replace();
            $groups .= $groupTemplate->template;
        }

        $matrix = new Template('admin/main/ranks', 'permission_matrix');
        $matrix->AddEntry('{groups}', $groups);
        $matrix->Replace();

        return $matrix->template;
    }

    private function HandleRankSubmission(): void
    {
        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
        {
            $this->AdminError(Translator::Get('admin.errors.invalid_request'));
            return;
        }

        $action = $this->PostedString('action');
        $rankID = $this->PostedID('rank_id');

        if (!in_array($action, ['create', 'edit', 'delete'], true))
        {
            $this->AdminError(Translator::Get('admin.errors.invalid_rank_action'));
            return;
        }

        try
        {
            [$actorPosition, $actorIsTop] = $this->ActorAuthority();
            $existing = $rankID > 0 ? RankController::GetByID($this->database, $rankID) : [];

            if ($action === 'delete')
            {
                if ($rankID <= 0 || empty($existing))
                {
                    $this->AdminError(Translator::Get('admin.errors.rank_not_found'));
                    return;
                }

                if (!$this->CanManageRankPosition($actorPosition, (int) $existing['rank_position'], $actorIsTop))
                {
                    $this->AdminError(Translator::Get('admin.errors.rank_manage_own'));
                    return;
                }

                $builtIn = RankController::IsBuiltIn((string) $existing['rank_name']);

                if ($builtIn && !$actorIsTop)
                {
                    $this->AdminError(Translator::Get('admin.errors.rank_builtin_top'));
                    return;
                }

                if ($builtIn)
                {
                    $this->AdminError(Translator::Get('admin.errors.rank_builtin_delete'));
                    return;
                }

                if (RankController::CountUsers($this->database, $rankID) > 0)
                {
                    $this->AdminError(Translator::Get('admin.errors.rank_in_use'));
                    return;
                }

                RankController::Delete($this->database, $rankID);
                AuditController::Log(
                    $this->database,
                    'rank.delete',
                    Translator::Get('audit_log.rank_deleted', ['name' => $existing['rank_name'], 'position' => (int) $existing['rank_position']]),
                    'rank',
                    $rankID
                );
                UrlManager::Redirect($this->AdminUrl('ranks'));
            }

            if ($action === 'edit' && empty($existing))
            {
                $this->AdminError(Translator::Get('admin.errors.rank_not_found'));
                return;
            }

            if ($action === 'edit' && !$this->CanManageRankPosition($actorPosition, (int) $existing['rank_position'], $actorIsTop))
            {
                $this->AdminError(Translator::Get('admin.errors.rank_manage_own'));
                return;
            }

            if ($action === 'edit' && RankController::IsBuiltIn((string) $existing['rank_name']) && !$actorIsTop)
            {
                $this->AdminError(Translator::Get('admin.errors.rank_builtin_top'));
                return;
            }

            $builtIn = $action === 'edit' && RankController::IsBuiltIn((string) $existing['rank_name']);

            $name = $this->PostedString('rank_name');

            // Built-in rank names are fixed: registration and other pages look
            // them up by name.
            if ($builtIn)
                $name = (string) $existing['rank_name'];

            $format = $this->PostedString('rank_format');
            $flags = $this->PostedPermissions();
            $rankPosition = $this->PostedID('rank_position');

            if ($builtIn)
            {
                $rankPosition = (int) $existing['rank_position'];
            }
            else
            {
                if ($rankPosition < 1 || $rankPosition > RankController::MAX_CUSTOM_POSITION)
                {
                    $this->AdminError(Translator::Get('admin.errors.rank_position_range'));
                    return;
                }

                if ($rankPosition >= $actorPosition)
                {
                    $this->AdminError(Translator::Get('admin.errors.rank_position_lower'));
                    return;
                }
            }

            if (mb_strlen($name) < 1 || mb_strlen($name) > 64)
            {
                $this->AdminError(Translator::Get('admin.errors.rank_name_length'));
                return;
            }

            if (mb_strlen($format) < 1 || mb_strlen($format) > 256)
            {
                $this->AdminError(Translator::Get('admin.errors.rank_format_length'));
                return;
            }

            $duplicate = RankController::GetByName($this->database, $name);
            if (!empty($duplicate) && (int) $duplicate['id'] !== $rankID)
            {
                $this->AdminError(Translator::Get('admin.errors.rank_exists'));
                return;
            }

            if ($action === 'edit' && $rankID === (int) SessionManager::UserValue('rank_id', 0))
            {
                $required = Permissions::ADMIN_PANEL_ACCESS | Permissions::MANAGING_ROLES;

                if (($flags & $required) !== $required)
                {
                    $this->AdminError(Translator::Get('admin.errors.rank_self_permissions'));
                    return;
                }
            }

            // Keep the built-in Admin rank as a recovery path even when another
            // custom rank also has administrative permissions.
            if ($action === 'edit' && $rankID === 1)
            {
                $required = Permissions::ADMIN_PANEL_ACCESS | Permissions::MANAGING_ROLES;

                if (($flags & $required) !== $required)
                {
                    $this->AdminError(Translator::Get('admin.errors.rank_admin_permissions'));
                    return;
                }
            }

            if ($action === 'edit')
            {
                RankController::Update($this->database, $rankID, $name, $format, $flags, $rankPosition);
                AuditController::Log(
                    $this->database,
                    'rank.update',
                    Translator::Get('audit_log.rank_updated', ['name' => $name, 'position' => $rankPosition]),
                    'rank',
                    $rankID
                );
            }
            else
            {
                RankController::Create($this->database, $name, $format, $flags, $rankPosition);
                AuditController::Log(
                    $this->database,
                    'rank.create',
                    Translator::Get('audit_log.rank_created', ['name' => $name, 'position' => $rankPosition]),
                    'rank',
                    (int) $this->database->LastInsertID()
                );
            }

            UrlManager::Redirect($this->AdminUrl('ranks'));
        }
        catch (Throwable $e)
        {
            error_log('BitBoard rank update failed: ' . $e->getMessage());
            $this->AdminError(Translator::Get('admin.errors.save_rank_failed'));
        }
    }

    private function BuildRankRow(array $rank, int $actorPosition, bool $actorIsTop): string
    {
        $rankID = (int) $rank['id'];
        $flags = (int) $rank['rank_flags'];
        $position = (int) $rank['rank_position'];
        $builtIn = RankController::IsBuiltIn((string) $rank['rank_name']);
        $canManage = $this->CanManageRankPosition($actorPosition, $position, $actorIsTop)
            && (!$builtIn || $actorIsTop);

        $permissionCount = 0;
        foreach (Permissions::GROUPS as $permissions)
            foreach ($permissions as $permission => $label)
                if (($flags & (int) $permission) !== 0)
                    $permissionCount++;

        $actions = '';

        if ($canManage)
        {
            $actions .= $this->BuildButton('edit-rank-' . $rankID, Translator::Get('admin.common.save'));

            if (!$builtIn)
                $actions .= $this->BuildButton('delete-rank-' . $rankID, Translator::Get('admin.common.delete'), 'danger-button');
        }

        $row = new Template('admin/main/ranks', 'rank');
        $row->AddEscapedEntry('{rank_id}', $rankID);
        $row->AddEscapedEntry('{rank_name}', $rank['rank_name']);
        $row->AddEscapedEntry('{rank_format}', $rank['rank_format']);
        $row->AddEscapedEntry('{rank_position}', $position);
        $row->AddEscapedEntry('{position_label}', Translator::Get('admin.ranks.position_label', ['position' => $position]));
        $row->AddEscapedEntry('{max_position}', max(1, min(RankController::MAX_CUSTOM_POSITION, $actorPosition - 1)));
        $row->AddEntry('{disabled}', $canManage ? '' : ' disabled');
        $row->AddEntry('{name_readonly}', $builtIn ? ' readonly' : '');
        $row->AddEntry('{position_readonly}', $builtIn ? ' readonly' : '');
        $row->AddEscapedEntry('{user_label}', $this->CountLabel((int) $rank['user_count'], 'user'));
        $row->AddEscapedEntry('{permission_label}', $this->CountLabel($permissionCount, 'permission'));
        $row->AddEntry('{builtin_badge}', $builtIn ? $this->BuildBadge('admin-rank-builtin', Translator::Get('admin.ranks.builtin')) : '');
        $row->AddEntry('{readonly_badge}', $canManage ? '' : $this->BuildBadge('admin-rank-readonly', Translator::Get('admin.ranks.readonly')));
        $row->AddEntry('{permissions}', $this->BuildPermissionMatrix($flags, 'rank-' . $rankID, !$canManage));
        $row->AddEntry('{actions}', $actions);
        $row->Replace();

        return $row->template;
    }

    private function BuildRanks(): string
    {
        [$actorPosition, $actorIsTop] = $this->ActorAuthority();
        $ranks = RankController::GetAll($this->database);
        $rows = '';

        foreach ($ranks as $rank)
            $rows .= $this->BuildRankRow($rank, $actorPosition, $actorIsTop);

        if ($rows === '')
            $rows = (new Template('admin/main/ranks', 'empty'))->template;

        $maxNewPosition = min(RankController::MAX_CUSTOM_POSITION, $actorPosition - 1);

        if ($maxNewPosition >= 1)
        {
            $create = new Template('admin/main/ranks', 'create');
            $create->AddEscapedEntry('{max_position}', $maxNewPosition);
            $create->AddEscapedEntry('{default_position}', min(10, $maxNewPosition));
            $create->AddEntry('{permissions}', $this->BuildPermissionMatrix(0, 'rank-new'));
            $create->Replace();
            $create = $create->template;
        }
        else
        {
            $create = (new Template('admin/main/ranks', 'no_create'))->template;
        }

        $content = new Template('admin/main', 'ranks');
        $content->AddEscapedEntry('{actor_position}', $actorPosition);
        $content->AddEntry('{create_rank}', $create);
        $content->AddEntry('{ranks}', $rows);
        $content->Replace();

        return $content->template;
    }

    private function WouldRemoveLastAdmin(array $user): bool
    {
        if (((int) $user['rank_flags'] & Permissions::ADMIN_PANEL_ACCESS) === 0)
            return false;

        return AccountController::CountWithAdminAccessExcept($this->database, (int) $user['id']) === 0;
    }

    private function HandleUserSubmission(): void
    {
        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
        {
            $this->AdminError(Translator::Get('admin.errors.invalid_request'));
            return;
        }

        $action = $this->PostedString('action');
        $userID = $this->PostedID('user_id');

        if (!in_array($action, ['edit', 'ban', 'unban'], true))
        {
            $this->AdminError(Translator::Get('admin.errors.invalid_user_action'));
            return;
        }

        try
        {
            if ($userID <= 1)
            {
                $this->AdminError(Translator::Get('admin.errors.user_not_found'));
                return;
            }

            $user = AccountController::GetWithRank($this->database, $userID);
            if (empty($user))
            {
                $this->AdminError(Translator::Get('admin.errors.user_not_found'));
                return;
            }

            $currentUserID = SessionManager::UserId();
            [$actorPosition] = $this->ActorAuthority();

            if (
                $userID !== $currentUserID
                && !$this->CanManageUserPosition($actorPosition, (int) $user['rank_position'])
            )
            {
                $this->AdminError(Translator::Get('admin.errors.user_manage_own'));
                return;
            }

            if ($action === 'ban' || $action === 'unban')
            {
                if ($userID === $currentUserID)
                {
                    $this->AdminError(Translator::Get('admin.errors.user_self_ban'));
                    return;
                }

                if ($action === 'ban')
                {
                    $reason = mb_substr($this->PostedString('reason'), 0, 500);
                    $duration = $this->PostedString('duration');
                    $durationDays = ctype_digit($duration) ? (int) $duration : -1;

                    if (mb_strlen($reason) < 3)
                    {
                        $this->AdminError(Translator::Get('admin.errors.ban_reason_required'));
                        return;
                    }

                    if (!array_key_exists($durationDays, BanController::DURATIONS))
                    {
                        $this->AdminError(Translator::Get('admin.errors.ban_length_invalid'));
                        return;
                    }

                    if (BanController::HasActive($this->database, $userID))
                    {
                        $this->AdminError(Translator::Get('admin.errors.user_already_banned'));
                        return;
                    }

                    if ($this->WouldRemoveLastAdmin($user))
                    {
                        $this->AdminError(Translator::Get('admin.errors.last_admin'));
                        return;
                    }

                    BanController::Create(
                        $this->database,
                        $userID,
                        $currentUserID,
                        $reason,
                        $durationDays
                    );

                    AuditController::Log(
                        $this->database,
                        'user.ban',
                        Translator::Get('audit_log.user_banned', [
                            'name' => $user['username'],
                            'duration' => strtolower(BanController::DurationLabel($durationDays)),
                            'reason' => $reason,
                        ]),
                        'user',
                        $userID
                    );
                }
                else
                {
                    if (!BanController::LiftActiveForUser($this->database, $userID, $currentUserID))
                    {
                        $this->AdminError(Translator::Get('admin.errors.user_not_banned'));
                        return;
                    }

                    AuditController::Log(
                        $this->database,
                        'user.unban',
                        Translator::Get('audit_log.ban_lifted', ['name' => $user['username']]),
                        'user',
                        $userID
                    );
                }

                UrlManager::Redirect($this->AdminUrl('users'));
            }

            $rankID = $this->PostedID('rank_id');
            $rank = $rankID > 0 ? RankController::GetByID($this->database, $rankID) : [];

            if (empty($rank))
            {
                $this->AdminError(Translator::Get('admin.errors.rank_invalid'));
                return;
            }

            if ((int) $rank['rank_position'] > $actorPosition)
            {
                $this->AdminError(Translator::Get('admin.errors.rank_higher'));
                return;
            }

            if ($userID === $currentUserID && $rankID !== (int) $user['rank_id'])
            {
                $this->AdminError(Translator::Get('admin.errors.user_self_rank'));
                return;
            }

            if (
                $rankID !== (int) $user['rank_id']
                && ((int) $rank['rank_flags'] & Permissions::ADMIN_PANEL_ACCESS) === 0
                && $this->WouldRemoveLastAdmin($user)
            )
            {
                $this->AdminError(Translator::Get('admin.errors.last_admin'));
                return;
            }

            $reputationValue = Request::Post('reputation');

            if ($reputationValue === '' || !preg_match('/^-?\d+$/', $reputationValue))
            {
                $this->AdminError(Translator::Get('admin.errors.reputation_integer'));
                return;
            }

            $reputation = (int) $reputationValue;

            if ($reputation < -999999 || $reputation > 999999)
            {
                $this->AdminError(Translator::Get('admin.errors.reputation_range'));
                return;
            }

            AccountController::SetRank($this->database, $userID, $rankID);
            AccountController::SetReputation($this->database, $userID, $reputation);
            AuditController::Log(
                $this->database,
                'user.update',
                Translator::Get('audit_log.user_updated', [
                    'name' => $user['username'],
                    'rank' => $rank['rank_name'],
                    'reputation' => $reputation,
                ]),
                'user',
                $userID
            );

            UrlManager::Redirect($this->AdminUrl('users'));
        }
        catch (Throwable $e)
        {
            error_log('BitBoard user update failed: ' . $e->getMessage());
            $this->AdminError(Translator::Get('admin.errors.save_user_failed'));
        }
    }

    private function HandleBanSubmission(): void
    {
        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
        {
            $this->AdminError(Translator::Get('admin.errors.invalid_request'));
            return;
        }

        $action = $this->PostedString('action');

        if ($action !== 'lift')
        {
            $this->AdminError(Translator::Get('admin.errors.invalid_ban_action'));
            return;
        }

        $banID = $this->PostedID('ban_id');
        $ban = BanController::GetByID($this->database, $banID);

        if (empty($ban))
        {
            $this->AdminError(Translator::Get('admin.errors.ban_not_found'));
            return;
        }

        if (BanController::Status($ban) !== 'active')
        {
            $this->AdminError(Translator::Get('admin.errors.ban_not_active'));
            return;
        }

        $target = AccountController::GetWithRank($this->database, (int) $ban['user_id']);

        if (empty($target))
        {
            $this->AdminError(Translator::Get('admin.errors.user_not_found'));
            return;
        }

        $currentUserID = SessionManager::UserId();
        [$actorPosition] = $this->ActorAuthority();

        if (
            (int) $target['id'] !== $currentUserID
            && !$this->CanManageUserPosition($actorPosition, (int) $target['rank_position'])
        )
        {
            $this->AdminError(Translator::Get('admin.errors.user_manage_own'));
            return;
        }

        BanController::Lift($this->database, $banID, $currentUserID);

        AuditController::Log(
            $this->database,
            'user.unban',
            Translator::Get('audit_log.ban_lifted', ['name' => $target['username']]),
            'user',
            (int) $target['id']
        );

        $status = $this->PostedString('status_filter');
        $status = in_array($status, ['active', 'expired', 'lifted'], true) ? $status : 'all';
        $returnUrl = $this->AdminUrl('bans');

        if ($status !== 'all')
            $returnUrl .= '?status=' . $status;

        UrlManager::Redirect($returnUrl);
    }

    private function BuildRankOptions(array $ranks, int $selectedID, bool $includeAll = false, ?int $maxPosition = null): string
    {
        $options = $includeAll
            ? $this->BuildOption('0', Translator::Get('admin.users.all_ranks'), $selectedID === 0)
            : '';

        foreach ($ranks as $rank)
        {
            $rankID = (int) $rank['id'];
            $rankPosition = (int) $rank['rank_position'];

            if ($maxPosition !== null && $rankPosition > $maxPosition)
                continue;

            $options .= $this->BuildOption(
                (string) $rankID,
                Translator::Get('admin.users.rank_option', [
                    'name' => $rank['rank_name'],
                    'position' => $rankPosition,
                ]),
                $rankID === $selectedID
            );
        }

        return $options;
    }

    private function BuildDurationOptions(): string
    {
        $options = '';

        foreach (BanController::DURATIONS as $days => $label)
            $options .= $this->BuildOption((string) $days, BanController::DurationLabel((int) $days), $days === 7);

        return $options;
    }

    private function BuildRegistrationModeOptions(string $selected): string
    {
        $options = '';

        foreach (RegistrationController::EMAIL_MODES as $mode => $label)
            $options .= $this->BuildOption($mode, Translator::Get('admin.registration_modes.' . $mode), $mode === $selected);

        return $options;
    }

    private function BuildLocaleOptions(string $selected): string
    {
        $options = '';

        foreach (Translator::AvailableLocales() as $code => $label)
            $options .= $this->BuildOption($code, $label, $code === $selected);

        return $options;
    }

    private function BuildTimezoneOptions(string $selected): string
    {
        $options = '';

        foreach (Timezone::Available() as $timezone)
        {
            $option = new Template('admin/main/settings', 'timezone_option');
            $option->AddEscapedEntry('{value}', $timezone);
            $option->Replace();
            $options .= $option->template;
        }

        return $options;
    }

    private function BuildMailTransportOptions(string $selected): string
    {
        $options = '';

        foreach (MailController::TRANSPORTS as $transport => $label)
            $options .= $this->BuildOption($transport, Translator::Get('admin.mail_transports.' . $transport), $transport === $selected);

        return $options;
    }

    private function BuildAttachmentFormatOptions(array $selected): string
    {
        $options = '';

        foreach (AttachmentController::SUPPORTED_FORMATS as $extension => $label)
        {
            $item = new Template('admin/main/settings', 'attachment_format');
            $item->AddEscapedEntry('{value}', $extension);
            $item->AddEscapedEntry('{label}', $label);
            $item->AddEntry('{checked}', in_array($extension, $selected, true) ? ' checked' : '');
            $item->Replace();
            $options .= $item->template;
        }

        return $options;
    }

    private function BuildUserRow(
        array $user,
        array $ranks,
        int $currentUserID,
        int $actorPosition
    ): string
    {
        $userID = (int) $user['id'];
        $activeBan = BanController::GetActiveForUser($this->database, $userID);
        $isBanned = !empty($activeBan);
        $isSelf = $userID === $currentUserID;
        $canManage = $isSelf || $this->CanManageUserPosition($actorPosition, (int) $user['rank_position']);
        $assignableRanks = array_values(array_filter(
            $ranks,
            static fn(array $rank): bool => strtolower(trim((string) $rank['rank_name'])) !== 'banned'
        ));

        $rankControl = '';
        $reputationDisabled = '';
        $actions = '';
        $badge = '';
        $banStatus = '';
        $moderationForm = '';
        $banModal = '';

        if (!$canManage)
        {
            $select = new Template('admin/main/users', 'rank_select_disabled');
            $select->AddEntry('{options}', $this->BuildRankOptions($ranks, (int) $user['rank_id']));
            $select->Replace();
            $rankControl = $select->template;
            $reputationDisabled = ' disabled';
            $badge = $this->BuildBadge('admin-user-readonly', Translator::Get('admin.ranks.readonly'));
        }
        elseif ($isSelf)
        {
            $static = new Template('admin/main/users', 'rank_static');
            $static->AddEscapedEntry('{user_id}', $userID);
            $static->AddEscapedEntry('{rank_name}', $user['rank_name']);
            $static->Replace();
            $rankControl = $static->template;
            $actions .= $this->BuildButton('edit-user-' . $userID, Translator::Get('admin.common.save'));
            $badge = $this->BuildBadge('admin-user-self', Translator::Get('admin.users.you'));
        }
        else
        {
            $select = new Template('admin/main/users', 'rank_select');
            $select->AddEntry('{options}', $this->BuildRankOptions($ranks, (int) $user['rank_id'], false, $actorPosition));
            $select->Replace();
            $rankControl = $select->template;
            $actions = $this->BuildButton('edit-user-' . $userID, Translator::Get('admin.common.save'));

            if ($isBanned)
            {
                $actions .= $this->BuildButton('moderate-user-' . $userID, Translator::Get('admin.users.unban'));
            }
            else
            {
                $trigger = new Template('admin/main/users', 'ban_trigger');
                $trigger->AddEscapedEntry('{user_id}', $userID);
                $trigger->Replace();
                $actions .= $trigger->template;

                $modal = new Template('admin/main/users', 'ban_modal');
                $modal->AddEscapedEntry('{user_id}', $userID);
                $modal->AddEscapedEntry('{username}', $user['username']);
                $modal->AddEntry('{duration_options}', $this->BuildDurationOptions());
                $modal->Replace();
                $banModal = $modal->template;
            }
        }

        if ($isBanned)
        {
            $status = new Template('admin/main/users', 'ban_status');
            $status->AddEntry('{status_class}', 'active');
            $status->AddEscapedEntry('{status_label}', empty($activeBan['expires_at'])
                ? Translator::Get('admin.users.permanently_banned')
                : Translator::Get('admin.status.banned_until', ['date' => BanController::ExpiryLabel((string) $activeBan['expires_at'])]));
            $status->AddEscapedEntry('{reason}', $activeBan['reason']);
            $status->AddEscapedEntry('{issued_at}', RelativeTime::Format($activeBan['issued_at'], false));
            $status->AddEscapedEntry('{issuer}', $activeBan['issuer_name'] ?: Translator::Get('admin.status.deleted_user'));
            $status->Replace();
            $banStatus = $status->template;

            if ($canManage && !$isSelf)
            {
                $form = new Template('admin/main/users', 'unban_form');
                $form->AddEscapedEntry('{user_id}', $userID);
                $form->Replace();
                $moderationForm = $form->template;
            }
        }

        $row = new Template('admin/main/users', 'user');
        $row->AddEscapedEntry('{user_id}', $userID);
        $row->AddEscapedEntry('{username}', $user['username']);
        $row->AddEscapedEntry('{email}', $user['email']);
        $row->AddEscapedEntry('{rank_name}', $user['rank_name']);
        $row->AddEscapedEntry('{reputation}', $user['reputation']);
        $row->AddEscapedEntry('{post_label}', $this->CountLabel((int) $user['post_count'], 'post'));
        $row->AddEscapedEntry('{thread_label}', $this->CountLabel((int) $user['thread_count'], 'thread'));
        $row->AddEscapedEntry('{joined}', RelativeTime::Format($user['reg_date'], false));
        $row->AddEscapedEntry('{last_active}', RelativeTime::Convert($user['last_active']));
        $row->AddEntry('{ban_class}', $isBanned ? ' is-banned' : '');
        $row->AddEntry('{ban_status}', $banStatus);
        $row->AddEntry('{moderation_form}', $moderationForm);
        $row->AddEntry('{ban_modal}', $banModal);
        $row->AddEntry('{rank_control}', $rankControl);
        $row->AddEntry('{reputation_disabled}', $reputationDisabled);
        $row->AddEntry('{actions}', $actions);
        $row->AddEntry('{readonly_badge}', $badge);
        $row->Replace();

        return $row->template;
    }

    private function BuildUsers(): string
    {
        $search = mb_substr(Request::Input('q'), 0, 64);

        $rankFilter = Request::IntInput('rank', 0) ?? 0;

        $page = 1;
        $parameters = $this->forumData->actionParameters;

        if (
            ($parameters[2] ?? '') === 'page'
            && isset($parameters[3])
            && is_string($parameters[3])
            && ctype_digit($parameters[3])
        )
            $page = (int) $parameters[3];

        if ($page <= 0)
            $page = 1;

        $ranks = RankController::GetAll($this->database);
        $rankIDs = array_map(static fn(array $rank): int => (int) $rank['id'], $ranks);

        if ($rankFilter > 0 && !in_array($rankFilter, $rankIDs, true))
            $rankFilter = 0;

        [$actorPosition] = $this->ActorAuthority();

        $perPage = 20;
        $total = AccountController::CountAdminUsers($this->database, $search, $rankFilter);
        $totalPages = max(1, (int) ceil($total / $perPage));

        $filterParameters = [];
        if ($search !== '')
            $filterParameters['q'] = $search;
        if ($rankFilter > 0)
            $filterParameters['rank'] = $rankFilter;

        $queryString = count($filterParameters) > 0 ? '?' . http_build_query($filterParameters) : '';

        if ($total > 0 && $page > $totalPages)
            UrlManager::Redirect($this->AdminUrl('users/page/' . $totalPages) . $queryString);

        $users = $total > 0
            ? AccountController::GetAdminUsers($this->database, $search, $rankFilter, ($page - 1) * $perPage, $perPage)
            : [];

        $rows = '';
        foreach ($users as $user)
            $rows .= $this->BuildUserRow(
                $user,
                $ranks,
                SessionManager::UserId(),
                $actorPosition
            );

        if ($rows === '')
            $rows = (new Template('admin/main/users', 'empty'))->template;

        $pagination = '';
        if ($totalPages > 1)
        {
            $widget = new PaginationWidget($page, $total, $perPage, $this->adminPath . '/users/page/', $filterParameters);
            $pagination = $widget->Template->template;
        }

        $content = new Template('admin/main', 'users');
        $content->AddEscapedEntry('{search}', $search);
        $content->AddEntry('{rank_filter_options}', $this->BuildRankOptions($ranks, $rankFilter, true));
        $content->AddEscapedEntry('{actor_position}', $actorPosition);
        $content->AddEscapedEntry('{total_label}', $this->CountLabel($total, 'member'));
        $content->AddEntry('{pagination}', $pagination);
        $content->AddEntry('{users}', $rows);
        $content->Replace();

        return $content->template;
    }

    private function BuildIcon(string $icon): string
    {
        $template = new Template('admin/main/shared', 'icon');
        $template->AddEscapedEntry('{icon}', $icon);
        $template->Replace();

        return $template->template;
    }

    private function BuildOption(string $value, string $label, bool $selected): string
    {
        $template = new Template('admin/main/shared', 'option');
        $template->AddEscapedEntry('{value}', $value);
        $template->AddEscapedEntry('{label}', $label);
        $template->AddEntry('{selected}', $selected ? ' selected' : '');
        $template->Replace();

        return $template->template;
    }

    private function BuildBadge(string $class, string $label): string
    {
        $template = new Template('admin/main/shared', 'badge');
        $template->AddEscapedEntry('{class}', $class);
        $template->AddEscapedEntry('{label}', $label);
        $template->Replace();

        return $template->template;
    }

    private function BuildButton(string $form, string $label, string $class = ''): string
    {
        $template = new Template('admin/main/shared', 'button');
        $template->AddEscapedEntry('{form}', $form);
        $template->AddEscapedEntry('{label}', $label);
        $template->AddEscapedEntry('{class}', $class);
        $template->Replace();

        return $template->template;
    }

    private function BuildQuickLink(string $url, string $icon, string $label): string
    {
        $template = new Template('admin/main/home', 'quick_link');
        $template->AddEscapedEntry('{url}', $url);
        $template->AddEscapedEntry('{icon}', $icon);
        $template->AddEscapedEntry('{label}', $label);
        $template->Replace();

        return $template->template;
    }

    private function BuildStatCard(string $label, string $value, string $icon, string $url = ''): string
    {
        $body = new Template('admin/main/home', 'stat_body');
        $body->AddEscapedEntry('{icon}', $icon);
        $body->AddEscapedEntry('{value}', $value);
        $body->AddEscapedEntry('{label}', $label);
        $body->Replace();

        $template = new Template('admin/main/home', $url !== '' ? 'stat_link' : 'stat');
        $template->AddEntry('{body}', $body->template);

        if ($url !== '')
            $template->AddEscapedEntry('{url}', $url);

        $template->Replace();

        return $template->template;
    }

    private function BuildPeriodLinks(int $activeDays): string
    {
        $links = '';

        foreach ([7, 14, 30] as $days)
        {
            $template = new Template('admin/main/home', 'period_link');
            $template->AddEscapedEntry('{url}', $this->AdminUrl('?days=' . $days));
            $template->AddEscapedEntry('{label}', Translator::Get('admin.home.period_' . $days));
            $template->AddEntry('{active_class}', $days === $activeDays ? ' is-active' : '');
            $template->Replace();
            $links .= $template->template;
        }

        return $links;
    }

    private function BuildTrend(int $current, int $previous): array
    {
        if ($previous === 0)
        {
            return $current > 0
                ? ['class' => 'is-up', 'label' => Translator::Get('admin.home.trend_new')]
                : ['class' => 'is-flat', 'label' => Translator::Get('admin.home.trend_none')];
        }

        $change = (int) round((($current - $previous) / $previous) * 100);

        if ($change > 0)
            return ['class' => 'is-up', 'label' => Translator::Get('admin.home.trend_up', ['percent' => $change])];

        if ($change < 0)
            return ['class' => 'is-down', 'label' => Translator::Get('admin.home.trend_down', ['percent' => $change])];

        return ['class' => 'is-flat', 'label' => Translator::Get('admin.home.trend_flat')];
    }

    private function GetDailyCounts(string $table, string $column, int $days = 14, bool $excludeSystem = false): array
    {
        $start = Timezone::StorageDateTime('today')->modify('-' . ($days - 1) . ' days');
        $counts = [];

        for ($i = 0; $i < $days; $i++)
        {
            $date = $start->modify('+' . $i . ' days')->format('Y-m-d');
            $counts[$date] = 0;
        }

        $sql = 'SELECT DATE(' . $column . ') AS day, COUNT(*) AS total
            FROM ' . $table . '
            WHERE ' . $column . ' >= ?'
            . ($excludeSystem ? ' AND is_system = 0' : '')
            . ' GROUP BY DATE(' . $column . ')';

        $rows = $this->database->Query($sql, $start->format('Y-m-d H:i:s'))->FetchAll();

        foreach ($rows as $row)
        {
            $day = (string) $row['day'];

            if (array_key_exists($day, $counts))
                $counts[$day] = (int) $row['total'];
        }

        return $counts;
    }

    private function GetPeriodTotal(
        string $table,
        string $column,
        int $start,
        int $end,
        bool $excludeSystem = false
    ): int
    {
        $sql = 'SELECT COUNT(*) AS total
            FROM ' . $table . '
            WHERE ' . $column . ' >= ? AND ' . $column . ' < ?'
            . ($excludeSystem ? ' AND is_system = 0' : '');

        $row = $this->database->Query(
            $sql,
            Timezone::StorageTimestamp($start),
            Timezone::StorageTimestamp($end)
        )->FetchArray();

        return (int) ($row['total'] ?? 0);
    }

    private function BuildActivityChart(string $title, string $icon, string $modifier, array $values, array $labels, array $trend): string
    {
        $maximum = count($values) > 0 ? max(1, max($values)) : 1;
        $total = array_sum($values);
        $bars = '';
        $count = count($values);
        $slot = $count > 0 ? 280 / $count : 0;
        $barWidth = max(4, (int) floor($slot * 0.6));
        $index = 0;

        foreach ($values as $value)
        {
            if ($value > 0)
            {
                $height = max(2, (int) round(($value / $maximum) * 64));
                $x = (int) round($index * $slot + ($slot - $barWidth) / 2);
                $y = 76 - $height;

                $bar = new Template('admin/main/home', 'chart_bar');
                $bar->AddEscapedEntry('{x}', $x);
                $bar->AddEscapedEntry('{y}', $y);
                $bar->AddEscapedEntry('{width}', $barWidth);
                $bar->AddEscapedEntry('{height}', $height);
                $bar->AddEscapedEntry('{modifier}', $modifier);
                $bar->AddEscapedEntry('{tooltip}', ($labels[$index] ?? '') . ': ' . $value);
                $bar->Replace();
                $bars .= $bar->template;
            }

            $index++;
        }

        $template = new Template('admin/main/home', 'chart');
        $template->AddEscapedEntry('{icon}', $icon);
        $template->AddEscapedEntry('{title}', $title);
        $template->AddEscapedEntry('{total}', number_format($total));
        $template->AddEscapedEntry('{aria_label}', Translator::Get('admin.home.chart_aria', ['title' => $title]));
        $template->AddEscapedEntry('{trend_class}', $trend['class'] ?? 'is-flat');
        $template->AddEscapedEntry('{trend_label}', $trend['label'] ?? '');
        $template->AddEntry('{bars}', $bars);
        $template->AddEntry('{chart_message}', $total === 0
            ? '<text x="140" y="42" text-anchor="middle" class="admin-chart-empty-text">'
                . htmlspecialchars(Translator::Get('admin.home.no_activity'), ENT_QUOTES, 'UTF-8') . '</text>'
            : '');
        $template->AddEscapedEntry('{first_label}', $labels[0] ?? '');
        $template->AddEscapedEntry('{last_label}', $labels[$count - 1] ?? '');
        $template->Replace();

        return $template->template;
    }

    private function BuildRecentThreads(): string
    {
        $rows = $this->database->Query('SELECT t.id, t.thread_title, t.thread_timestamp,
                f.forum_name, a.id AS author_id, a.username, r.rank_format
            FROM bit_threads AS t
            JOIN bit_forums AS f ON f.id = t.forum_id
            JOIN bit_accounts AS a ON a.id = t.user_id
            JOIN bit_ranks AS r ON r.id = a.rank_id
            ORDER BY t.thread_timestamp DESC, t.id DESC
            LIMIT 5')->FetchAll();

        if (empty($rows))
            return (new Template('admin/main/home', 'threads_empty'))->template;

        $html = '';

        foreach ($rows as $row)
        {
            $template = new Template('admin/main/home', 'thread');
            $template->AddEscapedEntry('{thread_title}', $row['thread_title']);
            $template->AddEntry('{thread_url}', UrlManager::ThreadUrl(
                (int) $row['id'],
                Slug::FromTitle($row['thread_title'])
            ));
            $template->AddEscapedEntry('{forum_name}', $row['forum_name']);
            $template->AddEntry('{author}', UsernameUtils::Format($row['rank_format'], $row['username']));
            $template->AddEscapedEntry('{author_url}', $this->serverPath . 'profile/' . (int) $row['author_id']);
            $template->AddEscapedEntry('{time}', RelativeTime::Convert($row['thread_timestamp']));
            $template->Replace();
            $html .= $template->template;
        }

        return $html;
    }

    private function BuildRecentMembers(): string
    {
        $rows = $this->database->Query('SELECT a.id, a.username, a.avatar, a.reg_date,
                r.rank_name, r.rank_format
            FROM bit_accounts AS a
            JOIN bit_ranks AS r ON r.id = a.rank_id
            WHERE a.is_system = 0
            ORDER BY a.reg_date DESC, a.id DESC
            LIMIT 5')->FetchAll();

        if (empty($rows))
            return (new Template('admin/main/home', 'members_empty'))->template;

        $html = '';

        foreach ($rows as $row)
        {
            $template = new Template('admin/main/home', 'member');
            $template->AddEntry('{avatar}', AvatarUtils::GetPath($row['avatar']));
            $template->AddEntry('{username}', UsernameUtils::Format($row['rank_format'], $row['username']));
            $template->AddEscapedEntry('{profile_url}', $this->serverPath . 'profile/' . (int) $row['id']);
            $template->AddEscapedEntry('{rank_name}', $row['rank_name']);
            $template->AddEscapedEntry('{joined}', RelativeTime::Convert($row['reg_date']));
            $template->Replace();
            $html .= $template->template;
        }

        return $html;
    }

    private function BuildDashboard(): string
    {
        $stats = $this->database->Query('SELECT
                (SELECT COUNT(*) FROM bit_accounts WHERE is_system = 0) AS members,
                (SELECT COUNT(*) FROM bit_threads) AS threads,
                (SELECT COUNT(*) FROM bit_posts) AS posts,
                (SELECT COUNT(*) FROM bit_forums) AS forums,
                (SELECT COUNT(*) FROM bit_reports WHERE status = \'open\') AS open_reports')->FetchArray();

        $online = AccountController::CountOnline($this->database);
        $canManageUsers = SessionManager::HasPermission(Permissions::MANAGING_USERS);
        $canManageRanks = SessionManager::HasPermission(Permissions::MANAGING_ROLES);
        $canViewReports = SessionManager::HasPermission(Permissions::VIEWING_REPORTS);

        $cards = '';
        $cards .= $this->BuildStatCard(Translator::Get('admin.home.stat_members'), number_format((int) ($stats['members'] ?? 0)), 'users', $this->serverPath . 'members/page/1');
        $cards .= $this->BuildStatCard(Translator::Get('admin.home.stat_threads'), number_format((int) ($stats['threads'] ?? 0)), 'messages', $this->serverPath);
        $cards .= $this->BuildStatCard(Translator::Get('admin.home.stat_posts'), number_format((int) ($stats['posts'] ?? 0)), 'message-2', $this->serverPath);
        $cards .= $this->BuildStatCard(Translator::Get('admin.home.stat_forums'), number_format((int) ($stats['forums'] ?? 0)), 'layout-grid', $this->AdminUrl('forums'));

        if ($canViewReports)
            $cards .= $this->BuildStatCard(Translator::Get('admin.home.stat_open_reports'), number_format((int) ($stats['open_reports'] ?? 0)), 'flag', $this->serverPath . 'reports/page/1');

        $cards .= $this->BuildStatCard(Translator::Get('admin.home.stat_online'), number_format($online), 'user-check', $this->serverPath . 'online');

        $days = Request::Input('days');
        $days = in_array($days, ['7', '14', '30'], true) ? (int) $days : 14;

        $threadCounts = $this->GetDailyCounts('bit_threads', 'thread_timestamp', $days);
        $postCounts = $this->GetDailyCounts('bit_posts', 'post_timestamp', $days);
        $memberCounts = $this->GetDailyCounts('bit_accounts', 'reg_date', $days, true);

        $labels = [];
        foreach (array_keys($threadCounts) as $date)
            $labels[] = RelativeTime::MonthDay($date);

        $currentStart = Timezone::StorageDateTime('today')->modify('-' . ($days - 1) . ' days')->getTimestamp();
        $previousStart = Timezone::StorageDateTime('today')->modify('-' . (($days - 1) + $days) . ' days')->getTimestamp();

        $threadPrevious = $this->GetPeriodTotal('bit_threads', 'thread_timestamp', $previousStart, $currentStart);
        $postPrevious = $this->GetPeriodTotal('bit_posts', 'post_timestamp', $previousStart, $currentStart);
        $memberPrevious = $this->GetPeriodTotal('bit_accounts', 'reg_date', $previousStart, $currentStart, true);

        $charts = $this->BuildActivityChart(Translator::Get('admin.home.chart_threads'), 'messages', 'is-threads', $threadCounts, $labels, $this->BuildTrend(array_sum($threadCounts), $threadPrevious))
            . $this->BuildActivityChart(Translator::Get('admin.home.chart_posts'), 'message-2', 'is-posts', $postCounts, $labels, $this->BuildTrend(array_sum($postCounts), $postPrevious))
            . $this->BuildActivityChart(Translator::Get('admin.home.chart_members'), 'user-plus', 'is-members', $memberCounts, $labels, $this->BuildTrend(array_sum($memberCounts), $memberPrevious));

        $usersLink = $canManageUsers
            ? $this->BuildQuickLink($this->AdminUrl('users'), 'users', Translator::Get('admin.nav.users'))
            : '';
        $bansLink = $canManageUsers
            ? $this->BuildQuickLink($this->AdminUrl('bans'), 'gavel', Translator::Get('admin.nav.bans'))
            : '';
        $ranksLink = $canManageRanks
            ? $this->BuildQuickLink($this->AdminUrl('ranks'), 'shield', Translator::Get('admin.nav.ranks'))
            : '';

        $content = new Template('admin/main', 'home');
        $content->AddEscapedEntry('{username}', SessionManager::UserValue('username', ''));
        $content->AddEscapedEntry('{rankname}', RankController::GetRankNameByID($this->database, (int) SessionManager::UserValue('rank_id', 0)));
        $content->AddEntry('{stats}', $cards);
        $content->AddEntry('{charts}', $charts);
        $content->AddEscapedEntry('{days}', $days);
        $content->AddEntry('{period_links}', $this->BuildPeriodLinks($days));
        $content->AddEntry('{recent_threads}', $this->BuildRecentThreads());
        $content->AddEntry('{recent_members}', $this->BuildRecentMembers());
        $content->AddEntry('{users_link}', $usersLink);
        $content->AddEntry('{bans_link}', $bansLink);
        $content->AddEntry('{ranks_link}', $ranksLink);
        $content->Replace();

        return $content->template;
    }

    private function BuildBans(): string
    {
        $status = Request::Input('status', 'all');
        $status = in_array($status, ['active', 'expired', 'lifted'], true) ? $status : 'all';

        $page = 1;
        $parameters = $this->forumData->actionParameters;

        if (
            ($parameters[2] ?? '') === 'page'
            && isset($parameters[3])
            && is_string($parameters[3])
            && ctype_digit($parameters[3])
        )
            $page = (int) $parameters[3];

        if ($page <= 0)
            $page = 1;

        [$actorPosition] = $this->ActorAuthority();
        $currentUserID = SessionManager::UserId();
        $perPage = 20;
        $total = BanController::Count($this->database, $status);
        $totalPages = max(1, (int) ceil($total / $perPage));

        $filterParameters = $status !== 'all' ? ['status' => $status] : [];
        $queryString = count($filterParameters) > 0 ? '?' . http_build_query($filterParameters) : '';

        if ($total > 0 && $page > $totalPages)
            UrlManager::Redirect($this->AdminUrl('bans/page/' . $totalPages) . $queryString);

        $bans = $total > 0
            ? BanController::GetPage($this->database, $status, ($page - 1) * $perPage, $perPage)
            : [];

        $rows = '';

        foreach ($bans as $ban)
        {
            $banStatus = BanController::Status($ban);
            $statusLabel = match ($banStatus)
            {
                'lifted' => Translator::Get('admin.status.lifted'),
                'expired' => Translator::Get('admin.status.expired'),
                default => empty($ban['expires_at']) ? Translator::Get('admin.status.permanent') : Translator::Get('admin.status.active'),
            };
            $statusMeta = '';

            if ($banStatus === 'lifted')
            {
                $meta = new Template('admin/main/bans', 'status_meta');
                $meta->AddEscapedEntry('{lifter}', $ban['lifter_name'] ?: Translator::Get('admin.status.deleted_user'));
                $meta->AddEscapedEntry('{lifted_at}', RelativeTime::Convert($ban['lifted_at']));
                $meta->Replace();
                $statusMeta = $meta->template;
            }

            $action = '';

            if (
                $banStatus === 'active'
                && (
                    (int) $ban['user_id'] === $currentUserID
                    || $this->CanManageUserPosition($actorPosition, (int) $ban['user_rank_position'])
                )
            )
            {
                $lift = new Template('admin/main/bans', 'lift_form');
                $lift->AddEscapedEntry('{ban_id}', $ban['id']);
                $lift->AddEscapedEntry('{status_filter}', $status);
                $lift->Replace();
                $action = $lift->template;
            }

            $row = new Template('admin/main/bans', 'row');
            $row->AddEscapedEntry('{profile_url}', $this->serverPath . 'profile/' . (int) $ban['user_id']);
            $row->AddEscapedEntry('{user_name}', $ban['user_name']);
            $row->AddEscapedEntry('{reason}', $ban['reason']);
            $row->AddEscapedEntry('{issued_at}', RelativeTime::Format($ban['issued_at'], false));
            $row->AddEscapedEntry('{issuer}', $ban['issuer_name'] ?: Translator::Get('admin.status.deleted_user'));
            $row->AddEscapedEntry('{expires_at}', BanController::ExpiryLabel(is_string($ban['expires_at']) ? $ban['expires_at'] : null));
            $row->AddEntry('{status_class}', $banStatus);
            $row->AddEscapedEntry('{status_label}', $statusLabel);
            $row->AddEntry('{status_meta}', $statusMeta);
            $row->AddEntry('{action}', $action);
            $row->Replace();
            $rows .= $row->template;
        }

        if ($rows === '')
            $rows = (new Template('admin/main/bans', 'empty'))->template;

        $statusOptions = $this->BuildOption('all', Translator::Get('admin.status.all_records'), $status === 'all')
            . $this->BuildOption('active', Translator::Get('admin.status.active'), $status === 'active')
            . $this->BuildOption('expired', Translator::Get('admin.status.expired'), $status === 'expired')
            . $this->BuildOption('lifted', Translator::Get('admin.status.lifted'), $status === 'lifted');

        $pagination = '';

        if ($totalPages > 1)
        {
            $widget = new PaginationWidget($page, $total, $perPage, $this->adminPath . '/bans/page/', $filterParameters);
            $pagination = $widget->Template->template;
        }

        $content = new Template('admin/main', 'bans');
        $content->AddEntry('{status_options}', $statusOptions);
        $content->AddEscapedEntry('{total_label}', $this->CountLabel($total, 'ban record'));
        $content->AddEntry('{pagination}', $pagination);
        $content->AddEntry('{rows}', $rows);
        $content->Replace();

        return $content->template;
    }

    private function HandleAuditSubmission(): void
    {
        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
        {
            $this->AdminError(Translator::Get('admin.errors.invalid_request'));
            return;
        }

        if ($this->PostedString('action') !== 'prune')
        {
            $this->AdminError(Translator::Get('admin.errors.invalid_audit_action'));
            return;
        }

        $days = $this->PostedID('days');

        if ($days < 1 || $days > 3650)
        {
            $this->AdminError(Translator::Get('admin.errors.retention_range'));
            return;
        }

        try
        {
            $removed = AuditController::Prune($this->database, $days);

            AuditController::Log(
                $this->database,
                'audit.prune',
                Translator::Get('audit_log.audit_pruned', ['count' => $removed, 'days' => $days]),
                'audit',
                0
            );

            SessionManager::AddInformation(
                'settings',
                Translator::Get('audit_log.audit_pruned', ['count' => $removed, 'days' => $days]),
                true,
                '53, 255, 53'
            );
        }
        catch (Throwable $e)
        {
            error_log('BitBoard audit prune failed: ' . $e->getMessage());
            $this->AdminError(Translator::Get('admin.errors.prune_failed'));
            return;
        }

        UrlManager::Redirect($this->AdminUrl('audit'));
    }

    private function ExportAudit(): void
    {
        $event = mb_substr(Request::Input('event'), 0, 64);
        $actor = mb_substr(Request::Input('actor'), 0, 64);

        try
        {
            $entries = AuditController::GetForExport($this->database, $event, $actor);
        }
        catch (Throwable $e)
        {
            error_log('BitBoard audit export query failed: ' . $e->getMessage());
            SessionManager::AddInformation('settings', Translator::Get('admin.errors.export_failed'), true);
            UrlManager::Redirect($this->AdminUrl('audit'));
        }

        $filename = 'audit-log-' . Timezone::Now()->format('Y-m-d') . '.csv';

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        $output = fopen('php://output', 'w');

        if ($output === false)
        {
            error_log('BitBoard audit export failed: unable to open the output stream.');
            SessionManager::AddInformation('settings', Translator::Get('admin.errors.export_failed'), true);
            UrlManager::Redirect($this->AdminUrl('audit'));
        }

        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, ['ID', 'Created', 'Actor', 'Action', 'Target type', 'Target ID', 'Details', 'IP']);

        foreach ($entries as $entry)
        {
            $actorName = !empty($entry['actor_name']) ? (string) $entry['actor_name'] : 'System';

            fputcsv($output, [
                (int) $entry['id'],
                (string) $entry['created_at'],
                $this->CsvCell($actorName),
                $this->CsvCell(AuditController::Label((string) $entry['action'])),
                $this->CsvCell((string) $entry['target_type']),
                (int) $entry['target_id'],
                $this->CsvCell((string) $entry['details']),
                $this->CsvCell((string) $entry['ip_address']),
            ]);
        }

        fclose($output);
        exit;
    }

    private function CsvCell(string $value): string
    {
        return preg_match('/^[=+\-@]/', $value) === 1 ? "'" . $value : $value;
    }

    private function BuildAudit(): string
    {
        $event = mb_substr(Request::Input('event'), 0, 64);
        $actor = mb_substr(Request::Input('actor'), 0, 64);

        $page = 1;
        $parameters = $this->forumData->actionParameters;

        if (
            ($parameters[2] ?? '') === 'page'
            && isset($parameters[3])
            && is_string($parameters[3])
            && ctype_digit($parameters[3])
        )
            $page = (int) $parameters[3];

        if ($page <= 0)
            $page = 1;

        $perPage = 30;
        $total = AuditController::Count($this->database, $event, $actor);
        $totalPages = max(1, (int) ceil($total / $perPage));

        $filterParameters = [];
        if ($event !== '')
            $filterParameters['event'] = $event;
        if ($actor !== '')
            $filterParameters['actor'] = $actor;

        $queryString = count($filterParameters) > 0 ? '?' . http_build_query($filterParameters) : '';
        $exportUrl = $this->AdminUrl('audit/export') . $queryString;

        if ($total > 0 && $page > $totalPages)
            UrlManager::Redirect($this->AdminUrl('audit/page/' . $totalPages) . $queryString);

        $entries = $total > 0
            ? AuditController::GetPage($this->database, $event, $actor, ($page - 1) * $perPage, $perPage)
            : [];

        $rows = '';

        foreach ($entries as $entry)
        {
            $row = new Template('admin/main/audit', 'row');
            $row->AddEscapedEntry('{created_at}', RelativeTime::Format($entry['created_at']));
            $row->AddEscapedEntry('{actor}', !empty($entry['actor_name']) ? $entry['actor_name'] : 'System');
            $row->AddEscapedEntry('{action}', AuditController::Label($entry['action']));
            $row->AddEscapedEntry('{details}', $entry['details']);
            $row->AddEscapedEntry('{ip}', $entry['ip_address'] !== '' ? $entry['ip_address'] : '—');
            $row->Replace();
            $rows .= $row->template;
        }

        if ($rows === '')
            $rows = (new Template('admin/main/audit', 'empty'))->template;

        $actionOptions = $this->BuildOption('0', Translator::Get('admin.status.all_actions'), $event === '');

        foreach (AuditController::GetActions($this->database) as $entry)
        {
            $key = (string) $entry['action'];
            $actionOptions .= $this->BuildOption($key, AuditController::Label($key), $key === $event);
        }

        $pagination = '';

        if ($totalPages > 1)
        {
            $widget = new PaginationWidget($page, $total, $perPage, $this->adminPath . '/audit/page/', $filterParameters);
            $pagination = $widget->Template->template;
        }

        $content = new Template('admin/main', 'audit');
        $content->AddEscapedEntry('{actor}', $actor);
        $content->AddEntry('{action_options}', $actionOptions);
        $content->AddEscapedEntry('{total_label}', $this->CountLabel($total, 'entry'));
        $content->AddEntry('{pagination}', $pagination);
        $content->AddEscapedEntry('{export_url}', $exportUrl);
        $content->AddEntry('{rows}', $rows);
        $content->Replace();

        return $content->template;
    }

    private function HandleThemeRequest(): void
    {
        $parameters = $this->forumData->actionParameters;
        $action = isset($parameters[2]) && is_string($parameters[2]) ? $parameters[2] : '';

        if ($action === '')
            return;

        $slug = isset($parameters[3]) && is_string($parameters[3]) ? $parameters[3] : '';

        if ($action === 'preview')
        {
            if (!ThemeController::SetPreview($slug))
            {
                $this->ThemeFlash(Translator::Get('admin.errors.theme_not_found'), false);
                UrlManager::Redirect($this->AdminUrl('themes'));
            }

            UrlManager::Redirect($this->serverPath);
        }

        if ($action === 'preview-exit')
        {
            ThemeController::ClearPreview();
            $this->ThemeFlash(Translator::Get('admin.themes.preview_mode_ended'), true);
            UrlManager::Redirect($this->AdminUrl('themes'));
        }

        if (!in_array($action, ['install', 'create', 'activate', 'delete'], true))
        {
            $this->ThemeFlash(Translator::Get('admin.errors.unknown_theme_action'), false);
            UrlManager::Redirect($this->AdminUrl('themes'));
        }

        if (!Request::IsPost())
            UrlManager::Redirect($this->AdminUrl('themes'));

        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
        {
            $this->ThemeFlash(Translator::Get('admin.errors.invalid_request'), false);
            UrlManager::Redirect($this->AdminUrl('themes'));
        }

        if ($action === 'install')
        {
            $file = isset($_FILES['theme_zip']) && is_array($_FILES['theme_zip']) ? $_FILES['theme_zip'] : [];
            $result = ThemeController::Install($file);
        }
        elseif ($action === 'create')
        {
            $name = Request::Post('theme_name');
            $slug = Request::Post('theme_slug');

            $result = ThemeController::Create(
                $name,
                $slug,
                (string) SessionManager::UserValue('username', '')
            );
        }
        elseif ($action === 'activate')
            $result = ThemeController::Activate($this->database, $slug);
        else
            $result = ThemeController::Delete($this->database, $slug);

        $this->ThemeFlash($result['message'], $result['ok']);
        UrlManager::Redirect($this->AdminUrl('themes'));
    }

    private function ThemeFlash(string $message, bool $success): void
    {
        SessionManager::AddInformation(
            'settings',
            $message,
            false,
            $success ? '53, 255, 53' : '255, 53, 53'
        );
    }

    private function HandleModRequest(): void
    {
        $parameters = $this->forumData->actionParameters;
        $action = isset($parameters[2]) && is_string($parameters[2]) ? $parameters[2] : '';

        if ($action === '')
            return;

        $slug = isset($parameters[3]) && is_string($parameters[3]) ? $parameters[3] : '';
        $modName = $slug;

        if ($slug !== '')
        {
            $inspection = ModManager::Inspect($slug);

            if (!empty($inspection['name']))
                $modName = (string) $inspection['name'];
        }

        if (!in_array($action, ['install', 'create', 'upgrade', 'enable', 'disable', 'delete', 'settings'], true))
        {
            $this->ThemeFlash(Translator::Get('admin.errors.unknown_mod_action'), false);
            UrlManager::Redirect($this->AdminUrl('mods'));
        }

        if (!Request::IsPost())
            UrlManager::Redirect($this->AdminUrl('mods'));

        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
        {
            $this->ThemeFlash(Translator::Get('admin.errors.invalid_request'), false);
            UrlManager::Redirect($this->AdminUrl('mods'));
        }

        if ($action === 'install')
        {
            $file = isset($_FILES['mod_zip']) && is_array($_FILES['mod_zip']) ? $_FILES['mod_zip'] : [];
            $result = ModController::Install($file);
        }
        elseif ($action === 'create')
        {
            $result = ModController::Create(
                Request::Post('mod_name'),
                Request::Post('mod_slug'),
                Request::Post('mod_desc'),
                Request::Post('mod_author')
            );
        }
        elseif ($action === 'upgrade')
        {
            $file = isset($_FILES['mod_zip']) && is_array($_FILES['mod_zip']) ? $_FILES['mod_zip'] : [];
            $result = ModController::Upgrade($slug, $file);
        }
        elseif ($action === 'settings')
            $result = ModController::SaveSettings($slug, Request::PostArray('settings'));
        elseif ($action === 'enable')
            $result = ModController::Enable($slug);
        elseif ($action === 'disable')
            $result = ModController::Disable($slug);
        else
            $result = ModController::Delete($slug);

        if ($result['ok'])
        {
            $auditName = $modName;

            if (in_array($action, ['install', 'create', 'upgrade'], true))
                $auditName = (string) ($result['name'] ?? $result['slug'] ?? Request::Post('mod_name'));

            $audit = [
                'install' => ['mod.install', 'audit_log.mod_installed'],
                'create' => ['mod.create', 'audit_log.mod_created'],
                'upgrade' => ['mod.upgrade', 'audit_log.mod_upgraded'],
                'enable' => ['mod.enable', 'audit_log.mod_enabled'],
                'disable' => ['mod.disable', 'audit_log.mod_disabled'],
                'delete' => ['mod.delete', 'audit_log.mod_deleted'],
                'settings' => ['mod.settings', 'audit_log.mod_settings_updated'],
            ];

            if (isset($audit[$action]))
                AuditController::Log(
                    $this->database,
                    $audit[$action][0],
                    Translator::Get($audit[$action][1], ['name' => $auditName !== '' ? $auditName : $slug]),
                    'mod',
                    0
                );
        }

        $this->ThemeFlash($result['message'], $result['ok']);
        UrlManager::Redirect($this->AdminUrl('mods'));
    }

    private function BuildMods(): string
    {
        $cards = '';

        foreach (ModManager::ListMods() as $mod)
            $cards .= $this->BuildModCard($mod);

        if ($cards === '')
            $cards = '<p class="admin-category-empty">' . htmlspecialchars(Translator::Get('admin.pages.no_mods'), ENT_QUOTES, 'UTF-8') . '</p>';

        $content = new Template('admin/main', 'mods');
        $content->AddEntry('{mods}', $cards);
        $content->AddEntry('{install_form}', $this->BuildModInstallForm());
        $content->AddEntry('{create_form}', $this->BuildModCreateForm());
        $content->Replace();

        return $content->template;
    }

    private function BuildModInstallForm(): string
    {
        $form = new Template('admin/main/mods', 'install');
        $form->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
        $form->Replace();

        return $form->template;
    }

    private function BuildModCreateForm(): string
    {
        $form = new Template('admin/main/mods', 'create');
        $form->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
        $form->Replace();

        return $form->template;
    }

    private function BuildModCard(array $mod): string
    {
        $actions = '';

        if ($mod['valid'])
        {
            $form = new Template('admin/main/mods', $mod['enabled'] ? 'disable_form' : 'enable_form');
            $form->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
            $form->AddEscapedEntry('{url}', $this->AdminUrl('mods/' . ($mod['enabled'] ? 'disable' : 'enable') . '/' . $mod['slug']));
            $form->Replace();
            $actions .= $form->template;
        }

        if ($mod['valid'] && !empty($mod['settings']))
        {
            $button = new Template('admin/main/mods', 'settings_button');
            $button->AddEscapedEntry('{slug}', $mod['slug']);
            $button->Replace();
            $actions .= $button->template;
        }

        if (!$mod['enabled'])
        {
            $upgrade = new Template('admin/main/mods', 'upgrade');
            $upgrade->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
            $upgrade->AddEscapedEntry('{url}', $this->AdminUrl('mods/upgrade/' . $mod['slug']));
            $upgrade->Replace();
            $actions .= $upgrade->template;

            $delete = new Template('admin/main/mods', 'delete_form');
            $delete->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
            $delete->AddEscapedEntry('{url}', $this->AdminUrl('mods/delete/' . $mod['slug']));
            $delete->AddEscapedEntry('{confirm}', Translator::Get('admin.mods.delete_confirm', ['name' => $mod['name']]));
            $delete->Replace();
            $actions .= $delete->template;
        }

        $badges = '';

        if ($mod['enabled'])
            $badges .= $this->BuildBadge('admin-theme-badge is-active', Translator::Get('admin.mods.enabled'));

        if (!$mod['valid'])
            $badges .= $this->BuildBadge('admin-theme-badge is-invalid', Translator::Get('admin.themes.invalid'));

        $meta = array_filter([$mod['version'], $mod['author']]);

        $card = new Template('admin/main/mods', 'mod');
        $card->AddEscapedEntry('{name}', $mod['name']);
        $card->AddEscapedEntry('{desc}', $mod['desc'] !== '' ? $mod['desc'] : Translator::Get('admin.mods.no_description'));
        $card->AddEscapedEntry('{meta}', count($meta) > 0 ? implode(' · ', $meta) : Translator::Get('admin.mods.mod'));
        $card->AddEscapedEntry('{enabled_class}', $mod['enabled'] ? ' is-active' : '');
        $card->AddEntry('{badges}', $badges);
        $card->AddEntry('{error}', $mod['error'] !== ''
            ? '<p class="admin-theme-error">' . Template::Escape($mod['error']) . '</p>'
            : ($mod['last_error'] !== '' ? '<p class="admin-theme-error">' . Template::Escape($mod['last_error']) . '</p>' : ''));
        $card->AddEntry('{actions}', $actions);
        $card->AddEntry('{settings}', $this->BuildModSettings($mod));
        $card->Replace();

        return $card->template;
    }

    private function BuildModSettings(array $mod): string
    {
        if (!$mod['valid'] || empty($mod['settings']))
            return '';

        $values = ModController::Settings($mod['slug']);
        $fields = '';

        foreach ($mod['settings'] as $field)
        {
            $key = (string) $field['key'];
            $fields .= $this->BuildModSettingField(
                $mod['slug'],
                $field,
                $values[$key] ?? $field['default']
            );
        }

        $form = new Template('admin/main/mods', 'settings');
        $form->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
        $form->AddEscapedEntry('{url}', $this->AdminUrl('mods/settings/' . $mod['slug']));
        $form->AddEscapedEntry('{slug}', $mod['slug']);
        $form->AddEscapedEntry('{name}', $mod['name']);
        $form->AddEntry('{fields}', $fields);
        $form->Replace();

        return $form->template;
    }

    private function BuildModSettingField(string $slug, array $field, mixed $value): string
    {
        $key = (string) $field['key'];
        $id = 'mod-setting-' . $slug . '-' . $key;
        $name = 'settings[' . $key . ']';
        $type = (string) $field['type'];
        $label = (string) $field['label'];
        $hint = (string) ($field['hint'] ?? '');

        if ($type === 'checkbox')
        {
            $template = new Template('admin/main/mods', 'settings_checkbox');
            $template->AddEscapedEntry('{id}', $id);
            $template->AddEscapedEntry('{name}', $name);
            $template->AddEscapedEntry('{label}', $label);
            $template->AddEscapedEntry('{hint}', $hint);
            $template->AddEntry('{checked}', $value ? ' checked' : '');
            $template->Replace();

            return $template->template;
        }

        if ($type === 'select')
        {
            $options = '';

            foreach (($field['options'] ?? []) as $optionValue => $optionLabel)
            {
                $option = new Template('admin/main/mods', 'settings_option');
                $option->AddEscapedEntry('{value}', $optionValue);
                $option->AddEscapedEntry('{label}', $optionLabel);
                $option->AddEntry('{selected}', (string) $value === (string) $optionValue ? ' selected' : '');
                $option->Replace();
                $options .= $option->template;
            }

            $template = new Template('admin/main/mods', 'settings_select');
            $template->AddEscapedEntry('{id}', $id);
            $template->AddEscapedEntry('{name}', $name);
            $template->AddEscapedEntry('{label}', $label);
            $template->AddEscapedEntry('{hint}', $hint);
            $template->AddEntry('{options}', $options);
            $template->Replace();

            return $template->template;
        }

        if ($type === 'textarea')
        {
            $template = new Template('admin/main/mods', 'settings_textarea');
            $template->AddEscapedEntry('{id}', $id);
            $template->AddEscapedEntry('{name}', $name);
            $template->AddEscapedEntry('{label}', $label);
            $template->AddEscapedEntry('{hint}', $hint);
            $template->AddEntry('{value}', Template::Escape($value));
            $template->Replace();

            return $template->template;
        }

        $inputType = in_array($type, ['password', 'url', 'email', 'number'], true) ? $type : 'text';
        $displayValue = $type === 'password' ? '' : (string) $value;
        $placeholder = $type === 'password' ? Translator::Get('admin.mods.keep_secret') : '';
        $step = $inputType === 'number' ? ' step="any"' : '';

        if ($hint !== '' && $placeholder !== '')
            $hint = $hint . ' ' . $placeholder;
        elseif ($placeholder !== '')
            $hint = $placeholder;

        $template = new Template('admin/main/mods', 'settings_field');
        $template->AddEscapedEntry('{id}', $id);
        $template->AddEscapedEntry('{name}', $name);
        $template->AddEscapedEntry('{label}', $label);
        $template->AddEscapedEntry('{type}', $inputType);
        $template->AddEscapedEntry('{value}', $displayValue);
        $template->AddEscapedEntry('{hint}', $hint);
        $template->AddEntry('{step}', $step);
        $template->Replace();

        return $template->template;
    }

    private function BuildThemes(): string
    {
        $cards = '';

        foreach (ThemeController::ListThemes($this->database) as $theme)
            $cards .= $this->BuildThemeCard($theme);

        if ($cards === '')
            $cards = '<p class="admin-category-empty">' . htmlspecialchars(Translator::Get('admin.pages.no_themes'), ENT_QUOTES, 'UTF-8') . '</p>';

        $content = new Template('admin/main', 'themes');
        $content->AddEntry('{themes}', $cards);
        $content->AddEntry('{install_form}', $this->BuildThemeInstallForm());
        $content->AddEntry('{create_form}', $this->BuildThemeCreateForm());
        $content->Replace();

        return $content->template;
    }

    private function BuildThemeCreateForm(): string
    {
        $form = new Template('admin/main/themes', 'create');
        $form->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
        $form->Replace();

        return $form->template;
    }

    private function BuildThemeInstallForm(): string
    {
        $form = new Template('admin/main/themes', 'install');
        $form->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
        $form->Replace();

        return $form->template;
    }

    private function BuildThemeCard(array $theme): string
    {
        $actions = '';

        if (!$theme['active'] && $theme['valid'])
        {
            $activate = new Template('admin/main/themes', 'activate_form');
            $activate->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
            $activate->AddEscapedEntry('{url}', $this->AdminUrl('themes/activate/' . $theme['slug']));
            $activate->Replace();
            $actions .= $activate->template;
        }

        if ($theme['valid'])
        {
            $link = new Template('admin/main/themes', $theme['preview'] ? 'preview_exit_link' : 'preview_link');
            $link->AddEscapedEntry('{url}', $theme['preview']
                ? $this->AdminUrl('themes/preview-exit')
                : $this->AdminUrl('themes/preview/' . $theme['slug']));
            $link->Replace();
            $actions .= $link->template;
        }

        if (!$theme['active'] && $theme['slug'] !== 'default')
        {
            $delete = new Template('admin/main/themes', 'delete_form');
            $delete->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
            $delete->AddEscapedEntry('{url}', $this->AdminUrl('themes/delete/' . $theme['slug']));
            $delete->AddEscapedEntry('{confirm}', Translator::Get('admin.themes.delete_confirm', ['name' => $theme['name']]));
            $delete->Replace();
            $actions .= $delete->template;
        }

        if ($theme['screenshot'] !== '')
        {
            $shot = new Template('admin/main/themes', 'screenshot');
            $shot->AddEscapedEntry('{url}', $theme['screenshot']);
            $shot->AddEscapedEntry('{name}', $theme['name']);
            $shot->Replace();
            $screenshot = $shot->template;
        }
        else
            $screenshot = (new Template('admin/main/themes', 'screenshot_empty'))->template;

        $badges = '';

        if ($theme['active'])
            $badges .= $this->BuildBadge('admin-theme-badge is-active', Translator::Get('admin.themes.active'));

        if ($theme['preview'])
            $badges .= $this->BuildBadge('admin-theme-badge is-preview', Translator::Get('admin.themes.preview'));

        if (!$theme['valid'])
            $badges .= $this->BuildBadge('admin-theme-badge is-invalid', Translator::Get('admin.themes.invalid'));

        $meta = array_filter([$theme['version'], $theme['author']]);

        $card = new Template('admin/main/themes', 'theme');
        $card->AddEscapedEntry('{name}', $theme['name']);
        $card->AddEscapedEntry('{desc}', $theme['desc'] !== '' ? $theme['desc'] : Translator::Get('admin.themes.no_description'));
        $card->AddEscapedEntry('{meta}', count($meta) > 0 ? implode(' · ', $meta) : Translator::Get('admin.themes.theme'));
        $card->AddEscapedEntry('{active_class}', $theme['active'] ? ' is-active' : '');
        $card->AddEntry('{badges}', $badges);
        $card->AddEntry('{screenshot}', $screenshot);
        $card->AddEntry('{error}', $theme['valid'] ? '' : '<p class="admin-theme-error">' . Template::Escape($theme['error']) . '</p>');
        $card->AddEntry('{actions}', $actions);
        $card->Replace();

        return $card->template;
    }

    private function BuildSettings(): string
    {
        $tabs = [
            'general' => [
                Translator::Get('admin.settings_tabs.general'),
                'ti-adjustments',
                'settings',
                Translator::Get('admin.settings_tabs.general_desc'),
            ],
            'avatars' => [
                Translator::Get('admin.settings_tabs.avatars'),
                'ti-photo',
                'settings/avatars',
                Translator::Get('admin.settings_tabs.avatars_desc'),
            ],
            'attachments' => [
                Translator::Get('admin.settings_tabs.attachments'),
                'ti-paperclip',
                'settings/attachments',
                Translator::Get('admin.settings_tabs.attachments_desc'),
            ],
            'registration' => [
                Translator::Get('admin.settings_tabs.registration'),
                'ti-user-plus',
                'settings/registration',
                Translator::Get('admin.settings_tabs.registration_desc'),
            ],
            'mail' => [
                Translator::Get('admin.settings_tabs.mail'),
                'ti-mail',
                'settings/mail',
                Translator::Get('admin.settings_tabs.mail_desc'),
            ],
        ];

        $tab = isset($this->forumData->actionParameters[2]) && is_string($this->forumData->actionParameters[2])
            ? $this->forumData->actionParameters[2]
            : 'general';

        if (!array_key_exists($tab, $tabs))
            UrlManager::Redirect($this->AdminUrl('settings'));

        $content = new Template('admin/main/settings', $tab);

        if ($tab === 'general')
        {
            $content->AddEscapedEntry('{forum_name}', $this->forumData->forum_name);
            $content->AddEscapedEntry('{forum_desc}', $this->forumData->forum_description);
            $content->AddEntry('{forum_online}', $this->forumData->forum_online ? 'checked' : '');
            $content->AddEscapedEntry('{forum_online_msg}', $this->forumData->forum_online_msg);
            $content->AddEntry('{forum_force_login}', $this->forumData->forum_force_login ? 'checked' : '');
            $content->AddEntry('{forum_credits}', $this->forumData->forum_credits ? 'checked' : '');
            $content->AddEntry('{forum_locale_options}', $this->BuildLocaleOptions((string) ($this->forumData->forum_locale ?? 'en')));
            $content->AddEntry('{forum_timezone_options}', $this->BuildTimezoneOptions((string) ($this->forumData->forum_timezone ?? 'UTC')));
            $content->AddEscapedEntry('{forum_timezone}', (string) ($this->forumData->forum_timezone ?? 'UTC'));
        }
        elseif ($tab === 'avatars')
        {
            $content->AddEntry('{avatar_uploads}', ($this->forumData->avatar_uploads ?? true) ? 'checked' : '');
            $content->AddEscapedEntry('{avatar_max_size}', max(1, (int) ($this->forumData->avatar_max_size ?? 2048)));
            $content->AddEscapedEntry('{avatar_formats}', (string) ($this->forumData->avatar_formats ?? 'jpg,png,webp,gif'));
            $content->AddEscapedEntry('{avatar_max_width}', max(0, (int) ($this->forumData->avatar_max_width ?? 0)));
            $content->AddEscapedEntry('{avatar_max_height}', max(0, (int) ($this->forumData->avatar_max_height ?? 0)));
        }
        elseif ($tab === 'attachments')
        {
            $config = AttachmentController::Config($this->forumData);
            $content->AddEntry('{attachment_uploads}', $config['enabled'] ? 'checked' : '');
            $content->AddEscapedEntry('{attachment_max_size}', $config['max_size_kb']);
            $content->AddEscapedEntry('{attachment_max_files}', $config['max_files']);
            $content->AddEntry('{attachment_format_options}', $this->BuildAttachmentFormatOptions($config['formats']));
        }
        else
        {
            if ($tab === 'registration')
            {
                $terms = trim((string) ($this->forumData->registration_terms ?? ''));

                if ($terms === '')
                    $terms = 'By registering, you agree to follow the forum rules and keep your account secure.';

                $emailMode = (string) ($this->forumData->registration_email_mode ?? 'off');

                if (!array_key_exists($emailMode, RegistrationController::EMAIL_MODES))
                    $emailMode = 'off';

                $domains = RegistrationController::ParseDomains((string) ($this->forumData->registration_email_domains ?? ''));

                $content->AddEscapedEntry('{registration_terms}', $terms);
                $content->AddEntry('{registration_enabled}', ($this->forumData->registration_enabled ?? true) ? 'checked' : '');
                $content->AddEscapedEntry('{registration_closed_message}', (string) ($this->forumData->registration_closed_message ?? 'Registration is currently closed. Please check back later.'));
                $content->AddEscapedEntry('{registration_min_delay}', max(0, min(60, (int) ($this->forumData->registration_min_delay ?? 3))));
                $content->AddEscapedEntry('{registration_ip_limit}', max(1, min(100, (int) ($this->forumData->registration_ip_limit ?? 5))));
                $content->AddEntry('{registration_mode_options}', $this->BuildRegistrationModeOptions($emailMode));
                $content->AddEscapedEntry('{registration_email_domains}', implode("\n", $domains));
            }
            else
            {
                $transport = (string) ($this->forumData->mail_transport ?? 'log');

                if (!array_key_exists($transport, MailController::TRANSPORTS))
                    $transport = 'log';

                $content->AddEntry('{mail_transport_options}', $this->BuildMailTransportOptions($transport));
                $content->AddEscapedEntry('{mail_from_name}', (string) ($this->forumData->mail_from_name ?? 'BitBoard'));
                $content->AddEscapedEntry('{mail_from_email}', (string) ($this->forumData->mail_from_email ?? ''));
            }
        }

        $content->Replace();

        $wrapper = new Template('admin/main', 'settings');
        $wrapper->AddEscapedEntry('{settings_description}', $tabs[$tab][3]);
        $wrapper->AddEntry('{settings_tabs}', $this->BuildSettingsTabs($tabs, $tab));
        $wrapper->AddEntry('{settings_content}', $content->template);
        $wrapper->Replace();

        return $wrapper->template;
    }

    private function BuildSettingsTabs(array $tabs, string $current): string
    {
        $items = '';

        foreach ($tabs as $key => [$label, $icon, $route])
        {
            $item = new Template('admin/main/settings', 'tab_item');
            $item->AddEscapedEntry('{url}', $this->AdminUrl($route));
            $item->AddEscapedEntry('{label}', $label);
            $item->AddEscapedEntry('{icon}', $icon);
            $item->AddEscapedEntry('{active_class}', $key === $current ? ' is-active' : '');
            $item->AddEntry('{aria_current}', $key === $current ? ' aria-current="page"' : '');
            $item->Replace();
            $items .= $item->template;
        }

        $nav = new Template('admin/main/settings', 'tabs');
        $nav->AddEntry('{items}', $items);
        $nav->Replace();

        return $nav->template;
    }

    private function BuildAdminNav(): string
    {
        $sections = [
            'home' => [Translator::Get('admin.nav.dashboard'), 'ti-home', ''],
            'settings' => [Translator::Get('admin.nav.settings'), 'ti-settings', 'settings'],
            'themes' => [Translator::Get('admin.nav.themes'), 'ti-palette', 'themes'],
            'mods' => [Translator::Get('admin.nav.mods'), 'ti-plug', 'mods'],
            'categories' => [Translator::Get('admin.nav.categories'), 'ti-category', 'categories'],
            'forums' => [Translator::Get('admin.nav.forums'), 'ti-messages', 'forums'],
            'prefixes' => [Translator::Get('admin.nav.prefixes'), 'ti-tag', 'prefixes'],
            'users' => [Translator::Get('admin.nav.users'), 'ti-users', 'users'],
            'bans' => [Translator::Get('admin.nav.bans'), 'ti-gavel', 'bans'],
            'ranks' => [Translator::Get('admin.nav.ranks'), 'ti-shield', 'ranks'],
            'audit' => [Translator::Get('admin.nav.audit'), 'ti-history', 'audit'],
        ];

        if (!SessionManager::HasPermission(Permissions::MANAGING_SETTINGS))
        {
            unset(
                $sections['settings'],
                $sections['themes'],
                $sections['categories'],
                $sections['forums'],
                $sections['prefixes']
            );
        }

        if (!SessionManager::HasPermission(Permissions::MANAGING_USERS))
            unset($sections['users']);

        if (!SessionManager::HasPermission(Permissions::MANAGING_USERS))
            unset($sections['bans']);

        if (!SessionManager::HasPermission(Permissions::MANAGING_ROLES))
            unset($sections['ranks']);

        if (!SessionManager::HasPermission(Permissions::VIEWING_AUDIT_LOG))
            unset($sections['audit']);

        if (!SessionManager::HasPermission(Permissions::MANAGING_MODS))
            unset($sections['mods']);

        $option = isset($this->forumData->actionParameters[1]) && is_string($this->forumData->actionParameters[1])
            ? $this->forumData->actionParameters[1]
            : '';
        $current = array_key_exists($option, $sections) ? $option : ($option === ModManager::ADMIN_NAMESPACE ? '' : 'home');
        $items = '';

        foreach ($sections as $key => [$label, $icon, $route])
        {
            $item = new Template('admin', 'nav_item');
            $item->AddEscapedEntry('{url}', $this->AdminUrl($route));
            $item->AddEscapedEntry('{label}', $label);
            $item->AddEscapedEntry('{icon}', $icon);
            $item->AddEscapedEntry('{active_class}', $key === $current ? ' is-active' : '');
            $item->AddEntry('{aria_current}', $key === $current ? ' aria-current="page"' : '');
            $item->Replace();
            $items .= $item->template;
        }

        $parameters = is_array($this->forumData->actionParameters) ? $this->forumData->actionParameters : [];
        $modSlug = $option === ModManager::ADMIN_NAMESPACE && isset($parameters[2]) && is_string($parameters[2]) ? $parameters[2] : '';
        $modPath = $option === ModManager::ADMIN_NAMESPACE
            ? implode('/', array_map(
                static fn (mixed $segment): string => is_string($segment) ? $segment : '',
                array_slice($parameters, 3)
            ))
            : '';

        $modItems = [];

        foreach (ModManager::AdminNavItems() as $modItem)
        {
            if ($modItem['permission'] > 0 && !SessionManager::HasPermission($modItem['permission']))
                continue;

            $modItems[] = $modItem;
        }

        $activeModIndex = -1;

        if ($option === ModManager::ADMIN_NAMESPACE)
        {
            foreach ($modItems as $index => $modItem)
            {
                if ($modItem['slug'] === $modSlug && $modItem['path'] === $modPath)
                {
                    $activeModIndex = $index;
                    break;
                }
            }

            if ($activeModIndex < 0)
            {
                foreach ($modItems as $index => $modItem)
                {
                    if ($modItem['slug'] !== $modSlug)
                        continue;

                    if ($modItem['path'] === '' || str_starts_with($modPath, $modItem['path'] . '/'))
                    {
                        $activeModIndex = $index;
                        break;
                    }
                }
            }
        }

        foreach ($modItems as $index => $modItem)
        {
            $isActive = $index === $activeModIndex;

            $item = new Template('admin', 'nav_item');
            $item->AddEscapedEntry('{url}', ModManager::AdminRouteUrl($modItem['slug'], $modItem['path'], $this->adminPath));
            $item->AddEscapedEntry('{label}', $modItem['label']);
            $item->AddEscapedEntry('{icon}', $modItem['icon']);
            $item->AddEscapedEntry('{active_class}', $isActive ? ' is-active' : '');
            $item->AddEntry('{aria_current}', $isActive ? ' aria-current="page"' : '');
            $item->Replace();
            $items .= $item->template;
        }

        $nav = new Template('admin', 'nav');
        $nav->AddEntry('{items}', $items);
        $nav->Replace();

        return $nav->template;
    }

    public function Do()
    {
        $this->CheckError();
        $this->template = new Template('admin', 'admin');
        $this->template->AddEscapedEntry('{admin_username}', SessionManager::UserValue('username', ''));
        $this->template->AddEntry('{admin_nav}', $this->BuildAdminNav());
        $this->template->AddEntry('{content}', $this->content);
        $this->template->AddEntry('{error}', $this->error);

        parent::RenderPage('admin');
    }
}

?>