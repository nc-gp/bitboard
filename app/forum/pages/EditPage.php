<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use Exception;

use App\Classes\LinkPolicy;
use App\Classes\Database;
use App\Classes\HtmlSanitizer;
use App\Classes\Mods\ModManager;
use App\Classes\PageBase;
use App\Classes\PageNotFoundException;
use App\Classes\Permissions;
use App\Classes\RelativeTime;
use App\Classes\Request;
use App\Classes\Response;
use App\Classes\SessionManager;
use App\Classes\Slug;
use App\Classes\Template;
use App\Classes\Text;
use App\Classes\Translator;
use App\Classes\UrlManager;
use App\Classes\UsernameUtils;
use App\Classes\AttachmentException;

use App\Forum\Controllers\AttachmentController;
use App\Forum\Controllers\ContentController;
use App\Forum\Controllers\MentionController;
use App\Forum\Controllers\PrefixController;
use App\Forum\Controllers\AuditController;
use App\Forum\Widgets\AttachmentWidget;
use App\Forum\Widgets\EditorWidget;

use App\Interfaces\PageInterface;

class EditPage extends PageBase implements PageInterface
{
    private const MAX_TITLE_LENGTH = 128;
    private const MAX_CONTENT_LENGTH = 4000;
    private const MAX_STORED_CONTENT_LENGTH = 4096;

    private string $type = '';
    private int $id = 0;
    private int $threadID = 0;
    private array $content = [];

    private bool $canEdit = false;
    private bool $canDelete = false;

    private string $heading = '';
    private string $subheading = '';
    private string $titleValue = '';
    private string $contentValue = '';
    private string $error = '';
    private string $cancelUrl = '';
    private int $prefixID = 0;
    private array $customPrefixes = [];
    private array $attachments = [];

    private bool $denied = false;
    private string $deniedMessage = '';

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->forumDesc = Translator::Get('edit.page_title');
        $this->UrlHandler();
    }

    private function UrlHandler(): void
    {
        if (!empty($this->forumData->actionParameters[1]))
            throw new PageNotFoundException();

        $isSubmission = Request::IsPost();

        $this->type = Request::Input('type');
        $this->id = Request::IntInput('id', 0) ?? 0;

        if (!in_array($this->type, ['thread', 'post'], true) || $this->id <= 0)
            throw new PageNotFoundException();

        if (!SessionManager::IsLogged())
        {
            if (Request::IsAjax())
                Response::Json([
                    'ok' => false,
                    'message' => Translator::Get('auth.session_expired'),
                    'redirect' => $this->serverPath . 'login',
                ], 401);

            UrlManager::Redirect($this->serverPath . 'login');
        }

        if ($this->type === 'thread')
            $this->LoadThread();
        else
            $this->LoadPost();

        if ($this->denied)
        {
            if (Request::IsAjax())
                Response::Json(['ok' => false, 'message' => $this->deniedMessage], 403);

            return;
        }

        if (!$isSubmission && Request::IsAjax())
            $this->RespondInlineForm();

        $this->forumDesc = $this->heading;
        $this->ogTitle = $this->heading . ' - ' . $this->forumName;
        $this->ogDescription = $this->subheading;

        if (!$isSubmission)
            return;

        $this->HandleSubmission();
    }

    private function LoadThread(): void
    {
        $thread = $this->database->Query('SELECT t.*, f.is_locked AS forum_locked, sf.is_locked AS subforum_locked
            FROM bit_threads AS t
            JOIN bit_forums AS f ON f.id = t.forum_id
            LEFT JOIN bit_subforums AS sf ON sf.id = t.subforum_id
            WHERE t.id = ?', $this->id)->FetchArray();

        if (empty($thread))
            throw new PageNotFoundException();

        $locked = (int) $thread['forum_locked'] === 1 || (int) ($thread['subforum_locked'] ?? 0) === 1;
        if ($locked && !SessionManager::HasPermission(Permissions::VIEWING_FORUM_LOCKED))
            UrlManager::Redirect($this->serverPath);

        $this->content = $thread;
        $this->threadID = $this->id;
        $this->canEdit = ContentController::CanEditThread((int) $thread['user_id']);
        $this->canDelete = ContentController::CanDeleteThread((int) $thread['user_id']);
        $this->heading = $this->canEdit ? Translator::Get('edit.edit_thread') : Translator::Get('edit.delete_thread');
        $this->subheading = Translator::Get($this->canEdit ? 'edit.editing_thread' : 'edit.deleting_thread', ['title' => $thread['thread_title']]);
        $this->cancelUrl = UrlManager::ThreadUrl($this->id, Slug::FromTitle($thread['thread_title']), 1);
        $this->titleValue = $thread['thread_title'];
        $this->contentValue = Text::FromHtml($thread['thread_content']);
        $this->customPrefixes = PrefixController::GetCustomPrefixes($this->database);
        $this->prefixID = (int) ($thread['prefix_id'] ?? 0);
        $this->attachments = AttachmentController::GetForContent($this->database, $this->id, 0);

        if (!$this->IsAllowedPrefix($this->prefixID))
            $this->prefixID = 0;

        if (!$this->canEdit && !$this->canDelete)
            $this->Deny(Translator::Get('edit.no_edit_permission'));
    }

    private function LoadPost(): void
    {
        $post = $this->database->Query('SELECT p.*, t.thread_title, t.forum_id, t.subforum_id,
                f.is_locked AS forum_locked, sf.is_locked AS subforum_locked
            FROM bit_posts AS p
            JOIN bit_threads AS t ON t.id = p.thread_id
            JOIN bit_forums AS f ON f.id = t.forum_id
            LEFT JOIN bit_subforums AS sf ON sf.id = t.subforum_id
            WHERE p.id = ?', $this->id)->FetchArray();

        if (empty($post))
            throw new PageNotFoundException();

        $locked = (int) $post['forum_locked'] === 1 || (int) ($post['subforum_locked'] ?? 0) === 1;
        if ($locked && !SessionManager::HasPermission(Permissions::VIEWING_FORUM_LOCKED))
            UrlManager::Redirect($this->serverPath);

        $this->content = $post;
        $this->threadID = (int) $post['thread_id'];
        $this->canEdit = ContentController::CanEditPost((int) $post['user_id']);
        $this->canDelete = ContentController::CanDeletePost((int) $post['user_id']);
        $this->heading = $this->canEdit ? Translator::Get('edit.edit_post') : Translator::Get('edit.delete_post');
        $this->subheading = Translator::Get($this->canEdit ? 'edit.editing_post' : 'edit.deleting_post', ['title' => $post['thread_title']]);
        $this->contentValue = Text::FromHtml($post['post_content']);
        $this->attachments = AttachmentController::GetForContent($this->database, $this->threadID, $this->id);

        $page = ContentController::PostPageNumber($this->database, $post);
        $this->cancelUrl = UrlManager::ThreadUrl(
            $this->threadID,
            Slug::FromTitle($post['thread_title']),
            $page
        ) . '#post-' . $this->id;

        if (!$this->canEdit && !$this->canDelete)
            $this->Deny(Translator::Get('edit.no_edit_permission'));
    }

    private function Deny(string $message): void
    {
        $this->denied = true;
        $this->deniedMessage = $message;
        $this->forumDesc = Translator::Get('errors.edit_denied');
    }

    private function FailEdit(string $message, int $status = 422): void
    {
        if (Request::IsAjax())
            Response::Json(['ok' => false, 'message' => $message], $status);

        $this->error = $message;
    }

    private function HandleSubmission(): void
    {
        $isAjax = Request::IsAjax();

        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
        {
            if ($isAjax)
                Response::Json(['ok' => false, 'message' => Translator::Get('edit.invalid_request')], 403);

            $this->error = Translator::Get('edit.invalid_request');
            return;
        }

        $action = Request::Post('action', 'save');

        if ($action === 'delete')
        {
            if (!$this->canDelete)
            {
                if ($isAjax)
                    Response::Json(['ok' => false, 'message' => Translator::Get('edit.no_delete_permission')], 403);

                $this->Deny(Translator::Get('edit.no_delete_permission'));
                return;
            }

            try
            {
                if ($this->type === 'thread')
                {
                    ContentController::DeleteThread($this->database, $this->id);

                    if (SessionManager::IsStaff())
                    {
                        AuditController::Log(
                            $this->database,
                            'thread.delete',
                            Translator::Get('audit_log.thread_deleted', ['title' => $this->content['thread_title']]),
                            'thread',
                            $this->id
                        );
                    }

                    $redirect = (int) ($this->content['subforum_id'] ?? -1) > 0
                        ? $this->serverPath . 'subforum/' . (int) $this->content['subforum_id'] . '/page/1'
                        : $this->serverPath . 'forum/' . (int) $this->content['forum_id'] . '/page/1';

                    if ($isAjax)
                        Response::Json([
                            'ok' => true,
                            'type' => 'thread',
                            'id' => $this->id,
                            'message' => Translator::Get('edit.delete_thread_success'),
                            'redirect' => $redirect,
                        ]);

                    UrlManager::Redirect($redirect);
                }

                ContentController::DeletePost($this->database, $this->id);

                if (SessionManager::IsStaff())
                {
                    AuditController::Log(
                        $this->database,
                        'post.delete',
                        Translator::Get('audit_log.post_deleted', ['id' => $this->id, 'title' => $this->content['thread_title']]),
                        'post',
                        $this->id
                    );
                }

                $redirect = UrlManager::ThreadUrl(
                    $this->threadID,
                    Slug::FromTitle($this->content['thread_title']),
                    1
                );

                if ($isAjax)
                    Response::Json([
                        'ok' => true,
                        'type' => 'post',
                        'id' => $this->id,
                        'message' => Translator::Get('edit.delete_post_success'),
                        'redirect' => $redirect,
                    ]);

                UrlManager::Redirect($redirect);
            }
            catch (Exception $e)
            {
                error_log('BitBoard content delete failed: ' . $e->getMessage());

                if ($isAjax)
                    Response::Json(['ok' => false, 'message' => Translator::Get('edit.delete_failed')], 500);

                $this->error = Translator::Get('edit.delete_failed');
            }

            return;
        }

        if (!$this->canEdit)
        {
            if ($isAjax)
                Response::Json(['ok' => false, 'message' => Translator::Get('edit.no_edit_permission')], 403);

            $this->Deny(Translator::Get('edit.no_edit_permission'));
            return;
        }

        $content = Request::Post('content');
        $this->contentValue = $content;

        if ($this->type === 'thread')
        {
            $title = Request::Post('thread_title');
            $this->titleValue = $title;

            $prefixID = Request::PostInt('prefix_id', 0) ?? 0;

            if ($prefixID !== 0 && !$this->IsAllowedPrefix($prefixID))
            {
                $this->FailEdit(Translator::Get('edit.invalid_prefix'));
                return;
            }

            $this->prefixID = $prefixID;

            if (mb_strlen($title) < 3)
            {
                $this->FailEdit(Translator::Get('edit.title_short'));
                return;
            }

            if (mb_strlen($title) > self::MAX_TITLE_LENGTH)
            {
                $this->FailEdit(Translator::Get('edit.title_long'));
                return;
            }
        }

        if ($content === '')
        {
            $this->FailEdit(Translator::Get('edit.message_required'));
            return;
        }

        if (mb_strlen($content) > self::MAX_CONTENT_LENGTH)
        {
            $this->FailEdit(Translator::Get('edit.message_long'));
            return;
        }

        $html = HtmlSanitizer::Sanitize(Text::ToHtml($content));

        if ($html === '')
        {
            $this->FailEdit(Translator::Get('edit.message_required'));
            return;
        }

        if (mb_strlen($html) > self::MAX_STORED_CONTENT_LENGTH)
        {
            $this->FailEdit(Translator::Get('edit.message_db_long'));
            return;
        }

        if (!LinkPolicy::IsAllowed())
        {
            $isThread = $this->type === 'thread';
            $links = array_merge(LinkPolicy::InHtml($html), LinkPolicy::InText($isThread ? $this->titleValue : ''));
            $known = array_merge(
                LinkPolicy::InHtml((string) $this->content[$isThread ? 'thread_content' : 'post_content']),
                LinkPolicy::InText((string) $this->content['thread_title'])
            );

            if (array_diff($links, $known) !== [])
            {
                $this->FailEdit(Translator::Get('edit.links_denied'));
                return;
            }
        }

        try
        {
            $attachmentConfig = AttachmentController::Config($this->forumData);
            $uploads = AttachmentController::ValidateUploads(Request::File('attachments'), $attachmentConfig);
        }
        catch (AttachmentException $e)
        {
            $this->FailEdit($e->getMessage());
            return;
        }

        $removeIDs = [];

        $removeAttachments = Request::PostArray('remove_attachments');

        if (!empty($removeAttachments))
        {
            foreach ($removeAttachments as $attachmentID)
            {
                if (is_string($attachmentID) && ctype_digit($attachmentID) && (int) $attachmentID > 0)
                    $removeIDs[] = (int) $attachmentID;
            }
        }

        $remainingAttachments = 0;

        foreach ($this->attachments as $attachment)
        {
            if (!in_array((int) $attachment['id'], $removeIDs, true))
                $remainingAttachments++;
        }

        if ($remainingAttachments + count($uploads) > $attachmentConfig['max_files'])
        {
            $this->FailEdit(Translator::Get('edit.attachment_limit', ['count' => $attachmentConfig['max_files']]));
            return;
        }

        try
        {
            $editorID = SessionManager::UserId();

            if ($this->type === 'thread')
            {
                ContentController::UpdateThread($this->database, $this->id, $editorID, $this->titleValue, $html, $this->prefixID);
                $uploaded = AttachmentController::StoreUploads($this->database, $uploads, $editorID, $this->id, 0);
                AttachmentController::DeleteForContent($this->database, $removeIDs, $this->id, 0);

                if ($uploaded !== [])
                {
                    $resolvedHtml = AttachmentController::ResolveInline($html, $uploaded);

                    if ($resolvedHtml !== $html)
                    {
                        $this->database->Query('UPDATE bit_threads SET thread_content = ? WHERE id = ?', $resolvedHtml, $this->id);
                        $html = $resolvedHtml;
                    }
                }

                if (SessionManager::IsStaff())
                {
                    AuditController::Log(
                        $this->database,
                        'thread.edit',
                        Translator::Get('audit_log.thread_edited', ['title' => $this->titleValue]),
                        'thread',
                        $this->id
                    );
                }

                $redirect = UrlManager::ThreadUrl($this->id, Slug::FromTitle($this->titleValue), 1);

                if ($isAjax)
                    Response::Json([
                        'ok' => true,
                        'message' => Translator::Get('edit.thread_updated'),
                        'type' => 'thread',
                        'id' => $this->id,
                        'redirect' => $redirect,
                    ]);

                UrlManager::Redirect($redirect);
            }

            ContentController::UpdatePost($this->database, $this->id, $editorID, $html);
            $uploaded = AttachmentController::StoreUploads($this->database, $uploads, $editorID, $this->threadID, $this->id);
            AttachmentController::DeleteForContent($this->database, $removeIDs, $this->threadID, $this->id);

            if ($uploaded !== [])
            {
                $resolvedHtml = AttachmentController::ResolveInline($html, $uploaded);

                if ($resolvedHtml !== $html)
                {
                    $this->database->Query('UPDATE bit_posts SET post_content = ? WHERE id = ?', $resolvedHtml, $this->id);
                    $html = $resolvedHtml;
                }
            }

            if (SessionManager::IsStaff())
            {
                AuditController::Log(
                    $this->database,
                    'post.edit',
                    Translator::Get('audit_log.post_edited', ['id' => $this->id, 'title' => $this->content['thread_title']]),
                    'post',
                    $this->id
                );
            }

            $updated = $this->database->Query('SELECT post_content, post_timestamp, post_edited_timestamp
                FROM bit_posts WHERE id = ?', $this->id)->FetchArray();
            $contentHtml = MentionController::Link(
                $this->database,
                HtmlSanitizer::Sanitize((string) ($updated['post_content'] ?? ''))
            );
            $contentHtml = (string) ModManager::ApplyFilter('post.display', $contentHtml, [
                'post_id' => $this->id,
                'thread_id' => $this->threadID,
                'user_id' => (int) ($this->content['user_id'] ?? 0),
            ]);
            $editedLabel = $this->EditedLabel(
                (string) ($updated['post_timestamp'] ?? ''),
                (string) ($updated['post_edited_timestamp'] ?? '')
            );
            $page = ContentController::PostPageNumber($this->database, $this->content);
            $redirect = UrlManager::ThreadUrl(
                $this->threadID,
                Slug::FromTitle($this->content['thread_title']),
                $page
            ) . '#post-' . $this->id;

            if ($isAjax)
                Response::Json([
                    'ok' => true,
                    'message' => Translator::Get('edit.post_updated'),
                    'type' => 'post',
                    'id' => $this->id,
                    'content_html' => $contentHtml,
                    'edited_label' => $editedLabel,
                    'redirect' => $redirect,
                ]);

            UrlManager::Redirect($redirect);
        }
        catch (Exception $e)
        {
            error_log('BitBoard content update failed: ' . $e->getMessage());
            $this->FailEdit(Translator::Get('edit.save_failed'), 500);
        }
    }

    /**
     * Check whether a prefix ID is an editable custom prefix.
     */
    private function IsAllowedPrefix(int $prefixID): bool
    {
        if ($prefixID <= 2)
            return $prefixID === 0;

        foreach ($this->customPrefixes as $prefix)
        {
            if ((int) $prefix['id'] === $prefixID)
                return true;
        }

        return false;
    }

    private function BuildPrefixField(): string
    {
        if ($this->type !== 'thread' || !$this->canEdit || count($this->customPrefixes) <= 0)
            return '';

        $options = '<option value="0"' . ($this->prefixID === 0 ? ' selected' : '') . '>' . Template::Escape(Translator::Get('post.no_prefix')) . '</option>';

        foreach ($this->customPrefixes as $prefix)
        {
            $id = (int) $prefix['id'];
            $selected = $this->prefixID === $id ? ' selected' : '';
            $options .= '<option value="' . $id . '"' . $selected . '>'
                . Template::Escape($prefix['prefix_name']) . '</option>';
        }

        $template = new Template('edit', 'prefix_field');
        $template->AddEntry('{options}', $options);
        $template->Replace();

        return $template->template;
    }

    private function BuildEditForm(): string
    {
        if (!$this->canEdit)
            return '';

        $titleField = '';
        if ($this->type === 'thread')
        {
            $titleTemplate = new Template('post', 'title_field');
            $titleTemplate->AddEscapedEntry('{thread_title}', $this->titleValue);
            $titleTemplate->Replace();
            $titleField = $titleTemplate->template;
        }

        $form = new Template('edit', 'form');
        $form->AddEscapedEntry('{type}', $this->type);
        $form->AddEscapedEntry('{id}', $this->id);
        $form->AddEscapedEntry('{content}', $this->contentValue);
        $form->AddEscapedEntry('{cancel_url}', $this->cancelUrl);
        $form->AddEscapedEntry('{draft_key}', 'u' . SessionManager::UserId() . '-edit-' . $this->type . '-' . $this->id);
        $form->AddEntry('{editor_toolbar}', (new EditorWidget())->Template);
        $form->AddEntry('{title_field}', $titleField);
        $form->AddEntry('{prefix_field}', $this->BuildPrefixField());
        $form->AddEntry('{existing_attachments}', AttachmentWidget::Manage($this->attachments));
        $form->AddEntry('{attachments_field}', AttachmentWidget::UploadField(
            'edit-attachments',
            AttachmentController::Config($this->forumData)
        ));
        $form->Replace();

        return $form->template;
    }

    private function RespondInlineForm(): void
    {
        if ($this->type !== 'post')
            Response::Text('Not found', 404);

        if (!$this->canEdit)
            Response::Json(['ok' => false, 'message' => Translator::Get('edit.no_edit_permission')], 403);

        $form = new Template('edit', 'inline_post');
        $form->AddEscapedEntry('{id}', $this->id);
        $form->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
        $form->AddEscapedEntry('{draft_key}', 'u' . SessionManager::UserId() . '-inline-edit-' . $this->id);
        $form->AddEntry('{editor_toolbar}', (new EditorWidget())->Template);
        $form->AddEscapedEntry('{content}', $this->contentValue);
        $form->Replace();

        Response::Text($form->template, 200, 'text/html; charset=UTF-8');
    }

    private function EditedLabel(string $createdAt, string $editedAt): string
    {
        if ($createdAt === '' || $editedAt === '' || $editedAt <= $createdAt)
            return '';

        return ' · ' . Translator::Get('thread.edited') . ' ' . RelativeTime::Convert($editedAt);
    }

    private function BuildDeleteForm(): string
    {
        if (!$this->canDelete)
            return '';

        $confirm = $this->type === 'thread'
            ? Translator::Get('edit.delete_thread_confirm')
            : Translator::Get('edit.delete_post_confirm');

        $form = new Template('edit', 'delete_form');
        $form->AddEscapedEntry('{type}', $this->type);
        $form->AddEscapedEntry('{id}', $this->id);
        $form->AddEscapedEntry('{delete_label}', $this->type === 'thread'
            ? Translator::Get('edit.delete_thread_action')
            : Translator::Get('edit.delete_post_action'));
        $form->AddEscapedEntry('{confirm}', $confirm);
        $form->AddEscapedEntry('{cancel_url}', $this->cancelUrl);
        $form->Replace();

        return $form->template;
    }

    private function BuildError(): string
    {
        if ($this->error === '')
            return '';

        $template = new Template('post', 'error');
        $template->AddEscapedEntry('{message}', $this->error);
        $template->Replace();

        return $template->template;
    }

    private function BuildHistory(): string
    {
        $rows = $this->type === 'thread'
            ? ContentController::GetThreadHistory($this->database, $this->id)
            : ContentController::GetPostHistory($this->database, $this->id);

        if (count($rows) <= 0)
        {
            $empty = new Template('edit', 'history_empty');
            return $empty->template;
        }

        $items = '';
        foreach ($rows as $row)
        {
            $title = '';
            if ($this->type === 'thread')
                $title = '<div class="edit-history-title">' . Template::Escape($row['thread_title']) . '</div>';

            $content = $this->type === 'thread' ? $row['thread_content'] : $row['post_content'];

            $item = new Template('edit', 'history_item');
            $item->AddEntry('{title}', $title);
            $item->AddEntry('{content}', MentionController::Link(
                $this->database,
                HtmlSanitizer::Sanitize($content)
            ));
            $item->AddEntry('{username}', UsernameUtils::Format($row['rank_format'], $row['username']));
            $item->AddEscapedEntry('{date}', RelativeTime::Format($row['edited_at']));
            $item->Replace();
            $items .= $item->template;
        }

        $history = new Template('edit', 'history');
        $history->AddEntry('{items}', $items);
        $history->Replace();

        return $history->template;
    }

    public function Do(): void
    {
        if ($this->denied)
        {
            http_response_code(403);

            $template = new Template('edit', 'denied');
            $template->AddEscapedEntry('{message}', $this->deniedMessage);
            $template->AddEscapedEntry('{back_url}', $this->cancelUrl);
            $template->Replace();
            $this->template = $template;

            parent::RenderPage('edit');
            return;
        }

        $this->template = new Template('edit', 'edit');
        $this->template->AddEscapedEntry('{heading}', $this->heading);
        $this->template->AddEscapedEntry('{subheading}', $this->subheading);
        $this->template->AddEntry('{error}', $this->BuildError());
        $this->template->AddEntry('{edit_form}', $this->BuildEditForm());
        $this->template->AddEntry('{delete_form}', $this->BuildDeleteForm());
        $this->template->AddEntry('{history}', $this->BuildHistory());

        parent::RenderPage('edit');
    }
}

?>
