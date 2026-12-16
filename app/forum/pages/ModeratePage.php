<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\Database;
use App\Classes\ForbiddenException;
use App\Classes\Mods\ModManager;
use App\Classes\PageBase;
use App\Classes\PageNotFoundException;
use App\Classes\Permissions;
use App\Classes\Request;
use App\Classes\Response;
use App\Classes\SessionManager;
use App\Classes\Slug;
use App\Classes\Template;
use App\Classes\Translator;
use App\Classes\UrlManager;

use App\Forum\Controllers\ThreadController;
use App\Forum\Controllers\AuditController;

use App\Interfaces\PageInterface;

/**
 * Staff thread moderation endpoint for pin and lock actions.
 */
class ModeratePage extends PageBase implements PageInterface
{
    private int $threadID = 0;
    private int $page = 1;
    private array $thread = [];
    private string $action = '';
    private int $permission = 0;

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->forumDesc = 'Moderate';
        $this->UrlHandler();
    }

    private function Forbidden(): void
    {
        throw new ForbiddenException();
    }

    private function JsonError(string $message, int $status): void
    {
        Response::Json(['ok' => false, 'message' => $message], $status);
    }

    private function UrlHandler(): void
    {
        if (!Request::IsPost())
        {
            if (Request::IsAjax())
                $this->JsonError(Translator::Get('thread.moderation_failed'), 405);

            throw new PageNotFoundException();
        }

        if (count($this->forumData->actionParameters) !== 1)
        {
            if (Request::IsAjax())
                $this->JsonError(Translator::Get('thread.moderation_failed'), 404);

            throw new PageNotFoundException();
        }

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

        $this->threadID = Request::PostInt('thread', 0) ?? 0;
        $this->page = max(1, Request::PostInt('page', 1) ?? 1);
        $this->action = Request::Post('action');

        if ($this->threadID <= 0)
        {
            if (Request::IsAjax())
                $this->JsonError(Translator::Get('thread.moderation_failed'), 404);

            throw new PageNotFoundException();
        }

        $this->thread = $this->database->Query('SELECT t.id, t.thread_title, t.is_pinned, t.is_closed,
                f.is_locked AS forum_locked, sf.is_locked AS subforum_locked
            FROM bit_threads AS t
            JOIN bit_forums AS f ON f.id = t.forum_id
            LEFT JOIN bit_subforums AS sf ON sf.id = t.subforum_id
            WHERE t.id = ?', $this->threadID)->FetchArray();

        if (empty($this->thread))
        {
            if (Request::IsAjax())
                $this->JsonError(Translator::Get('thread.moderation_failed'), 404);

            throw new PageNotFoundException();
        }

        $locked = (int) $this->thread['forum_locked'] === 1 || (int) ($this->thread['subforum_locked'] ?? 0) === 1;
        if ($locked && !SessionManager::HasPermission(Permissions::VIEWING_FORUM_LOCKED))
        {
            if (Request::IsAjax())
                $this->JsonError(Translator::Get('thread.moderation_denied'), 403);

            $this->Forbidden();
        }

        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
        {
            if (Request::IsAjax())
                $this->JsonError(Translator::Get('auth.invalid_request'), 403);

            $this->Forbidden();
        }

        if (!in_array($this->action, ['pin', 'unpin', 'lock', 'unlock'], true))
        {
            if (Request::IsAjax())
                $this->JsonError(Translator::Get('thread.moderation_failed'), 400);

            throw new PageNotFoundException();
        }

        $this->permission = in_array($this->action, ['pin', 'unpin'], true)
            ? Permissions::PINNING_THREADS
            : Permissions::LOCKING_THREADS;

        if (!SessionManager::HasPermission($this->permission))
        {
            if (Request::IsAjax())
                $this->JsonError(Translator::Get('thread.moderation_denied'), 403);

            $this->Forbidden();
        }

        $this->Apply();
    }

    private function Apply(): void
    {
        $isPinAction = in_array($this->action, ['pin', 'unpin'], true);
        $pinned = $isPinAction
            ? $this->action === 'pin'
            : (int) $this->thread['is_pinned'] === 1;
        $locked = $isPinAction
            ? (int) $this->thread['is_closed'] === 1
            : $this->action === 'lock';

        if ($isPinAction)
        {
            ThreadController::SetPinned($this->database, $this->threadID, $this->action === 'pin');

            ModManager::Dispatch('thread.pinned', [
                'thread_id' => $this->threadID,
                'user_id' => SessionManager::UserId(),
                'pinned' => $this->action === 'pin',
            ]);
        }
        else
        {
            ThreadController::SetClosed($this->database, $this->threadID, $this->action === 'lock');

            ModManager::Dispatch('thread.locked', [
                'thread_id' => $this->threadID,
                'user_id' => SessionManager::UserId(),
                'locked' => $this->action === 'lock',
            ]);
        }

        $labels = [
            'pin' => 'Pinned',
            'unpin' => 'Unpinned',
            'lock' => 'Locked',
            'unlock' => 'Unlocked',
        ];

        AuditController::Log(
            $this->database,
            'thread.' . $this->action,
            sprintf('%s thread "%s".', $labels[$this->action], $this->thread['thread_title']),
            'thread',
            $this->threadID
        );

        if (Request::IsAjax())
        {
            $messageKeys = [
                'pin' => 'thread.pinned',
                'unpin' => 'thread.unpinned',
                'lock' => 'thread.locked',
                'unlock' => 'thread.unlocked',
            ];

            $closedNotice = new Template('thread', 'closed_notice');
            $closedNotice->Replace();

            Response::Json([
                'ok' => true,
                'message' => Translator::Get($messageKeys[$this->action]),
                'thread_id' => $this->threadID,
                'pinned' => $pinned,
                'locked' => $locked,
                'next_pin_action' => $pinned ? 'unpin' : 'pin',
                'next_pin_label' => Translator::Get($pinned ? 'thread.unpin' : 'thread.pin'),
                'next_pin_icon' => 'ti-pin',
                'next_lock_action' => $locked ? 'unlock' : 'lock',
                'next_lock_label' => Translator::Get($locked ? 'thread.unlock' : 'thread.lock'),
                'next_lock_icon' => $locked ? 'ti-lock-open' : 'ti-lock',
                'pinned_label' => Translator::Get('thread.pinned'),
                'locked_label' => Translator::Get('thread.locked'),
                'reply_hint_open' => Translator::Get('thread.reply_hint'),
                'reply_hint_staff' => Translator::Get('thread.reply_hint_staff'),
                'closed_notice_html' => $closedNotice->template,
            ]);
        }

        UrlManager::Redirect(UrlManager::ThreadUrl(
            $this->threadID,
            Slug::FromTitle($this->thread['thread_title']),
            $this->page
        ));
    }

    public function Do(): void
    {
        // The endpoint responds during construction.
    }
}

?>
