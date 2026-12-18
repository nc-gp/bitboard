<?php

declare(strict_types=1);

namespace App\Forum\Pages\Admin;

use App\Classes\Request;
use App\Classes\UrlManager;
use App\Classes\Template;
use App\Classes\Translator;
use App\Forum\Controllers\AuditController;
use App\Forum\Controllers\CategoryController;
use App\Forum\Controllers\ForumController;
use App\Forum\Controllers\SubForumController;
use Throwable;

class ForumsSection extends AdminSection
{
    public function Handle(): string
    {
        if (Request::IsPost())
            $this->HandleForumSubmission();

        return $this->BuildForums();
    }

    private function HandleForumSubmission(): void
    {
        if (!$this->CsrfValid())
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
            $options .= AdminUi::Option((string) $categoryID, $category['category_name'], $categoryID === $selectedID);
        }

        return $options;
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
        $row->AddEntry('{icon_preview}', AdminUi::Icon($iconName));
        $row->AddEntry('{locked_badge}', $isLocked ? AdminUi::Badge('admin-forum-locked', Translator::Get('admin.common.locked')) : '');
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
}

?>
