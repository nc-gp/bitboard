<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use Exception;
use Throwable;

use App\Classes\LinkPolicy;
use App\Classes\Database;
use App\Classes\FloodControl;
use App\Classes\HtmlSanitizer;
use App\Classes\PageBase;
use App\Classes\PageNotFoundException;
use App\Classes\Permissions;
use App\Classes\Request;
use App\Classes\Response;
use App\Classes\SessionManager;
use App\Classes\Slug;
use App\Classes\Template;
use App\Classes\Text;
use App\Classes\Translator;
use App\Classes\UrlManager;
use App\Classes\AttachmentException;

use App\Forum\Controllers\AttachmentController;
use App\Forum\Controllers\ContentController;
use App\Forum\Controllers\PostController;
use App\Forum\Controllers\PendingPostController;
use App\Forum\Controllers\PrefixController;
use App\Forum\Controllers\PublishController;
use App\Forum\Controllers\ThreadController;
use App\Forum\Controllers\ThreadReadController;
use App\Forum\Widgets\AttachmentWidget;
use App\Forum\Widgets\EditorWidget;

use App\Interfaces\PageInterface;

class PostPage extends PageBase implements PageInterface
{
    private const MAX_TITLE_LENGTH = 128;
    private const MAX_CONTENT_LENGTH = 4000;
    private const MAX_STORED_CONTENT_LENGTH = 4096;

    private string $mode = '';
    private int $forumID = 0;
    private int $subforumID = -1;
    private int $threadID = 0;
    private int $returnPage = 1;

    private array $thread = [];
    private string $targetForumName = '';
    private string $subforumName = '';

    private string $heading = '';
    private string $subheading = '';
    private string $submitLabel = '';
    private string $titleValue = '';
    private string $contentValue = '';
    private string $error = '';
    private int $floodWait = 0;
    private string $cancelUrl = '';
    private int $prefixID = 0;
    private array $customPrefixes = [];

    private bool $denied = false;
    private string $deniedMessage = '';
    private bool $ajax = false;

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->forumDesc = Translator::Get('post.page_title');
        $this->UrlHandler();
    }

    private function UrlHandler(): void
    {
        if (!empty($this->forumData->actionParameters[1]))
            throw new PageNotFoundException();

        $isSubmission = Request::IsPost();

        $this->ajax = $isSubmission && (Request::IsAjax() || Request::Post('ajax') === '1');

        $threadID = Request::IntInput('thread', 0) ?? 0;
        $forumID = Request::IntInput('forum', 0) ?? 0;
        $subforumID = Request::IntInput('subforum', 0) ?? 0;
        $page = Request::IntInput('page', 1) ?? 1;
        $quote = Request::Input('quote');

        if ($threadID <= 0 && $forumID <= 0)
            throw new PageNotFoundException();

        if (!SessionManager::IsLogged())
            UrlManager::Redirect($this->serverPath . 'login');

        if ($threadID > 0)
        {
            $this->mode = 'reply';
            $this->SetupReply($threadID, $page, $quote);
        }
        else
        {
            $this->mode = 'thread';
            $this->SetupNewThread($forumID, $subforumID);
        }

        if ($this->denied)
        {
            if ($this->ajax)
                $this->RespondJson(['error' => $this->deniedMessage], 403);

            return;
        }

        $this->forumDesc = $this->heading;
        $this->ogTitle = $this->heading . ' - ' . $this->forumName;
        $this->ogDescription = $this->subheading;

        if (!$isSubmission)
            return;

        $this->HandleSubmission();

        if ($this->ajax && $this->error !== '')
            $this->RespondJson(['error' => $this->error], $this->floodWait > 0 ? 429 : 422);
    }

    private function SetupReply(int $threadID, int $page, string $quote = ''): void
    {
        $thread = $this->database->Query('SELECT t.id, t.thread_title, t.thread_content, t.is_closed, t.forum_id, t.subforum_id,
                u.username AS author_name,
                f.forum_name, f.is_locked AS forum_locked,
                sf.subforum_name, sf.is_locked AS subforum_locked
            FROM bit_threads AS t
            JOIN bit_accounts AS u ON u.id = t.user_id
            JOIN bit_forums AS f ON f.id = t.forum_id
            LEFT JOIN bit_subforums AS sf ON sf.id = t.subforum_id
            WHERE t.id = ?', $threadID)->FetchArray();

        if (empty($thread))
            throw new PageNotFoundException();

        $this->thread = $thread;
        $this->threadID = $threadID;
        $this->forumID = (int) $thread['forum_id'];
        $this->targetForumName = $thread['forum_name'];
        $this->returnPage = max(1, $page);

        $locked = (int) $thread['forum_locked'] === 1 || (int) ($thread['subforum_locked'] ?? 0) === 1;

        if ($locked && !SessionManager::HasPermission(Permissions::VIEWING_FORUM_LOCKED))
            UrlManager::Redirect($this->serverPath);

        $this->cancelUrl = UrlManager::ThreadUrl(
            $threadID,
            Slug::FromTitle($thread['thread_title']),
            $this->returnPage
        );
        $this->heading = Translator::Get('post.reply_heading');
        $this->subheading = Translator::Get('post.reply_subheading', ['title' => $thread['thread_title']]);
        $this->submitLabel = Translator::Get('post.reply_submit');

        if ($quote !== '')
            $this->contentValue = $this->BuildQuote($quote);

        if ((int) $thread['is_closed'] === 1 && !SessionManager::IsStaff())
        {
            $this->Deny(Translator::Get('post.deny_closed'));
            return;
        }

        if (!SessionManager::HasPermission(Permissions::CREATING_POSTS))
        {
            $this->Deny(Translator::Get('post.deny_reply'));
            return;
        }

        if ($locked && !SessionManager::HasPermission(Permissions::CREATING_POSTS_LOCKED))
        {
            $this->Deny(Translator::Get('post.deny_reply_locked'));
            return;
        }
    }

    /**
     * Load the requested post or thread opener as a plain-text quote.
     */
    private function BuildQuote(string $quote): string
    {
        if ($quote === 'thread')
            return Text::Quote($this->thread['thread_content'], $this->thread['author_name']);

        if (!ctype_digit($quote) || (int) $quote <= 0)
            return '';

        $post = $this->database->Query('SELECT p.post_content, a.username
            FROM bit_posts AS p
            JOIN bit_accounts AS a ON a.id = p.user_id
            WHERE p.id = ? AND p.thread_id = ?', (int) $quote, $this->threadID)->FetchArray();

        if (empty($post))
            return '';

        return Text::Quote($post['post_content'], $post['username']);
    }

    private function SetupNewThread(int $forumID, int $subforumID): void
    {
        $forum = $this->database->Query('SELECT id, forum_name, is_locked FROM bit_forums WHERE id = ?', $forumID)->FetchArray();

        if (empty($forum))
            throw new PageNotFoundException();

        $this->forumID = (int) $forum['id'];
        $this->targetForumName = $forum['forum_name'];
        $locked = (int) $forum['is_locked'] === 1;

        if ($subforumID > 0)
        {
            $subforum = $this->database->Query('SELECT id, forum_id, subforum_name, is_locked
                FROM bit_subforums WHERE id = ? AND forum_id = ?', $subforumID, $this->forumID)->FetchArray();

            if (empty($subforum))
                throw new PageNotFoundException();

            $this->subforumID = (int) $subforum['id'];
            $this->subforumName = $subforum['subforum_name'];
            $locked = $locked || (int) $subforum['is_locked'] === 1;
        }

        if ($locked && !SessionManager::HasPermission(Permissions::VIEWING_FORUM_LOCKED))
            UrlManager::Redirect($this->serverPath);

        $this->cancelUrl = $this->serverPath
            . ($this->subforumID > 0 ? 'subforum/' . $this->subforumID : 'forum/' . $this->forumID)
            . '/page/1';
        $this->heading = Translator::Get('post.new_thread_heading');
        $this->subheading = Translator::Get('post.new_thread_subheading', ['forum' => $this->targetForumName])
            . ($this->subforumName !== '' ? ' / ' . $this->subforumName : '');
        $this->submitLabel = Translator::Get('post.create_submit');
        $this->customPrefixes = PrefixController::GetCustomPrefixes($this->database);

        if (!SessionManager::HasPermission(Permissions::CREATING_THREADS))
        {
            $this->Deny(Translator::Get('post.deny_create'));
            return;
        }

        if ($locked && !SessionManager::HasPermission(Permissions::CREATING_THREADS_LOCKED))
        {
            $this->Deny(Translator::Get('post.deny_create_locked'));
            return;
        }
    }

    private function Deny(string $message): void
    {
        $this->denied = true;
        $this->deniedMessage = $message;
        $this->forumDesc = Translator::Get('errors.post_denied');
    }

    private function HandleSubmission(): void
    {
        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
        {
            $this->error = Translator::Get('post.invalid_request');
            return;
        }

        $content = Request::Post('content');
        $this->contentValue = $content;

        if ($this->mode === 'thread')
        {
            $title = Request::Post('thread_title');
            $this->titleValue = $title;

            $prefixID = Request::PostInt('prefix_id', 0) ?? 0;

            if ($prefixID !== 0 && !$this->IsAllowedPrefix($prefixID))
            {
                $this->error = Translator::Get('post.invalid_prefix');
                return;
            }

            $this->prefixID = $prefixID;

            if (mb_strlen($title) < 3)
            {
                $this->error = Translator::Get('post.title_short');
                return;
            }

            if (mb_strlen($title) > self::MAX_TITLE_LENGTH)
            {
                $this->error = Translator::Get('post.title_long');
                return;
            }
        }

        if ($content === '')
        {
            $this->error = Translator::Get('post.message_required');
            return;
        }

        if (mb_strlen($content) > self::MAX_CONTENT_LENGTH)
        {
            $this->error = Translator::Get('post.message_long');
            return;
        }

        $html = HtmlSanitizer::Sanitize(Text::ToHtml($content));

        if ($html === '')
        {
            $this->error = Translator::Get('post.message_required');
            return;
        }

        if (mb_strlen($html) > self::MAX_STORED_CONTENT_LENGTH)
        {
            $this->error = Translator::Get('post.message_db_long');
            return;
        }

        if (!LinkPolicy::IsAllowed())
        {
            $links = array_merge(LinkPolicy::InHtml($html), LinkPolicy::InText($this->titleValue));

            if ($this->mode !== 'thread')
                $links = LinkPolicy::NotInThread($this->database, $this->threadID, $links);

            if ($links !== [])
            {
                $this->error = Translator::Get('post.links_denied');
                return;
            }
        }

        try
        {
            $uploads = AttachmentController::ValidateUploads(
                Request::File('attachments'),
                AttachmentController::Config($this->forumData)
            );
        }
        catch (AttachmentException $e)
        {
            $this->error = $e->getMessage();
            return;
        }

        $requiresApproval = PendingPostController::IsRequired($this->database, SessionManager::UserId());

        if ($requiresApproval && PendingPostController::CountForUser($this->database, SessionManager::UserId()) >= PendingPostController::MAX_PER_MEMBER)
        {
            $this->error = Translator::Get('post.pending_limit', ['count' => PendingPostController::MAX_PER_MEMBER]);
            return;
        }

        $this->floodWait = FloodControl::Attempt($this->database, $this->forumData, FloodControl::POST);

        if ($this->floodWait > 0)
        {
            $this->error = FloodControl::Message(FloodControl::POST, $this->floodWait);
            Response::RetryAfter($this->floodWait);
            return;
        }

        try
        {
            $userId = SessionManager::UserId();

            if ($requiresApproval)
                $this->Hold($userId, $content, $html, $uploads);

            if ($this->mode === 'thread')
            {
                $newThreadID = ThreadController::Create(
                    $this->database,
                    $userId,
                    $this->titleValue,
                    $html,
                    false,
                    false,
                    $this->prefixID,
                    $this->forumID,
                    $this->subforumID
                );

                if ($newThreadID <= 0)
                    throw new Exception('The new thread ID could not be determined.');

                $uploaded = [];

                if (count($uploads) > 0)
                {
                    try
                    {
                        $uploaded = AttachmentController::StoreUploads(
                            $this->database,
                            $uploads,
                            $userId,
                            $newThreadID,
                            0
                        );
                    }
                    catch (\Throwable $e)
                    {
                        ContentController::DeleteThread($this->database, $newThreadID);
                        throw $e;
                    }
                }

                $html = PublishController::ResolveUploads($this->database, $newThreadID, 0, $html, $uploaded);
                $threadUrl = PublishController::AnnounceThread(
                    $this->database,
                    $newThreadID,
                    $userId,
                    SessionManager::UserValue('username', ''),
                    $this->forumID,
                    $this->subforumID,
                    $this->targetForumName,
                    $this->subforumName,
                    $this->titleValue,
                    $content,
                    $html
                );

                if ($this->ajax)
                {
                    $this->RespondJson([
                        'thread_id' => $newThreadID,
                        'thread_url' => $threadUrl,
                        'redirect' => $threadUrl,
                    ]);
                }

                UrlManager::Redirect($threadUrl);
            }

            $newPostID = PostController::Create($this->database, $userId, $this->threadID, $html);

            if ($newPostID <= 0)
                throw new Exception('The new post ID could not be determined.');

            $uploaded = [];

            if (count($uploads) > 0)
            {
                try
                {
                    $uploaded = AttachmentController::StoreUploads(
                        $this->database,
                        $uploads,
                        $userId,
                        $this->threadID,
                        $newPostID
                    );
                }
                catch (\Throwable $e)
                {
                    ContentController::DeletePost($this->database, $newPostID);
                    throw $e;
                }
            }

            $html = PublishController::ResolveUploads($this->database, $this->threadID, $newPostID, $html, $uploaded);

            ThreadReadController::MarkRead($this->database, $userId, $this->threadID, $newPostID);

            $reply = PublishController::AnnounceReply(
                $this->database,
                $newPostID,
                $this->threadID,
                $this->thread['thread_title'],
                $userId,
                SessionManager::UserValue('username', ''),
                $content,
                $html
            );

            if ($this->ajax)
            {
                $this->RespondJson([
                    'post_id' => $newPostID,
                    'post_url' => $reply['url'],
                    'page' => $reply['page'],
                ]);
            }

            UrlManager::Redirect($reply['url']);
        }
        catch (Exception $e)
        {
            FloodControl::Release($this->database, FloodControl::POST);
            error_log('BitBoard post creation failed: ' . $e->getMessage());
            $this->error = Translator::Get('post.save_failed');
        }
    }

    /**
     * Keep the post for staff review instead of publishing it, then show the author what happens next.
     */
    private function Hold(int $userID, string $content, string $html, array $uploads): void
    {
        $pendingID = PendingPostController::Create(
            $this->database,
            $userID,
            $this->threadID,
            $this->forumID,
            $this->subforumID,
            $this->prefixID,
            $this->mode === 'thread' ? $this->titleValue : '',
            $content,
            $html
        );

        $pending = PendingPostController::GetByID($this->database, $pendingID);

        if (empty($pending))
            throw new Exception('The held post could not be loaded.');

        try
        {
            $uploaded = AttachmentController::StoreUploads($this->database, $uploads, $userID, 0, 0, $pendingID);

            // Attachment links are longer than their tokens; find out now, not when staff approve the post.
            if (mb_strlen(AttachmentController::ResolveInline($html, $uploaded)) > self::MAX_STORED_CONTENT_LENGTH)
                throw new Exception('The held post is too long after resolving its attachments.');
        }
        catch (Throwable $e)
        {
            AttachmentController::DeletePending($this->database, $userID, $pendingID);
            PendingPostController::Discard($this->database, $pendingID);
            throw $e;
        }

        PendingPostController::NotifyStaff($this->database, $pending);

        $url = $this->serverPath . 'post?' . http_build_query($this->mode === 'reply'
            ? ['thread' => $this->threadID, 'page' => $this->returnPage, 'held' => 1]
            : ['forum' => $this->forumID, 'subforum' => $this->subforumID, 'held' => 1]);

        if ($this->ajax)
        {
            $this->RespondJson([
                'pending' => true,
                'message' => Translator::Get('post.held_reply'),
                'redirect' => $url,
            ]);
        }

        UrlManager::Redirect($url);
    }

    private function RespondJson(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    private function BuildContextFields(): string
    {
        if ($this->mode === 'reply')
        {
            return '<input type="hidden" name="thread" value="' . $this->threadID . '">'
                . '<input type="hidden" name="page" value="' . $this->returnPage . '">';
        }

        $fields = '<input type="hidden" name="forum" value="' . $this->forumID . '">';

        if ($this->subforumID > 0)
            $fields .= '<input type="hidden" name="subforum" value="' . $this->subforumID . '">';

        return $fields;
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
        if ($this->mode !== 'thread' || count($this->customPrefixes) <= 0)
            return '';

        $options = '<option value="0"' . ($this->prefixID === 0 ? ' selected' : '') . '>' . Template::Escape(Translator::Get('post.no_prefix')) . '</option>';

        foreach ($this->customPrefixes as $prefix)
        {
            $id = (int) $prefix['id'];
            $selected = $this->prefixID === $id ? ' selected' : '';
            $options .= '<option value="' . $id . '"' . $selected . '>'
                . Template::Escape($prefix['prefix_name']) . '</option>';
        }

        $template = new Template('post', 'prefix_field');
        $template->AddEntry('{options}', $options);
        $template->Replace();

        return $template->template;
    }

    private function BuildDraftKey(): string
    {
        $userID = SessionManager::UserId();

        if ($this->mode === 'thread')
            return 'u' . $userID . '-thread-' . $this->forumID . '-' . max(0, $this->subforumID);

        return 'u' . $userID . '-reply-' . $this->threadID;
    }

    private function BuildTitleField(): string
    {
        if ($this->mode !== 'thread')
            return '';

        $template = new Template('post', 'title_field');
        $template->AddEscapedEntry('{thread_title}', $this->titleValue);
        $template->Replace();

        return $template->template;
    }

    public function Do(): void
    {
        if (!$this->denied && !Request::IsPost() && Request::HasQuery('held'))
        {
            $template = new Template('post', 'held');
            $template->AddEscapedEntry('{message}', Translator::Get($this->mode === 'reply' ? 'post.held_reply' : 'post.held_thread'));
            $template->AddEscapedEntry('{back_url}', $this->cancelUrl);
            $template->Replace();
            $this->template = $template;

            parent::RenderPage('post');
            return;
        }

        if ($this->denied)
        {
            http_response_code(403);

            $template = new Template('post', 'denied');
            $template->AddEscapedEntry('{message}', $this->deniedMessage);
            $template->AddEscapedEntry('{back_url}', $this->cancelUrl);
            $template->Replace();
            $this->template = $template;

            parent::RenderPage('post');
            return;
        }

        $this->template = new Template('post', 'post');
        $this->template->AddEscapedEntry('{heading}', $this->heading);
        $this->template->AddEscapedEntry('{subheading}', $this->subheading);
        $this->template->AddEscapedEntry('{submit_label}', $this->submitLabel);
        $this->template->AddEscapedEntry('{cancel_url}', $this->cancelUrl);
        $this->template->AddEscapedEntry('{content}', $this->contentValue);
        $this->template->AddEscapedEntry('{draft_key}', $this->BuildDraftKey());
        $this->template->AddEntry('{editor_toolbar}', (new EditorWidget())->Template);
        $this->template->AddEntry('{title_field}', $this->BuildTitleField());
        $this->template->AddEntry('{prefix_field}', $this->BuildPrefixField());
        $this->template->AddEntry('{context_fields}', $this->BuildContextFields());
        $this->template->AddEntry('{attachments_field}', AttachmentWidget::UploadField(
            'post-attachments',
            AttachmentController::Config($this->forumData)
        ));
        $this->template->AddEntry('{error}', $this->BuildError());

        parent::RenderPage('post');
    }
}

?>
