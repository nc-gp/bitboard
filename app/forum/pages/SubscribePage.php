<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use App\Classes\Database;
use App\Classes\ForbiddenException;
use App\Classes\PageBase;
use App\Classes\PageNotFoundException;
use App\Classes\Permissions;
use App\Classes\Request;
use App\Classes\Response;
use App\Classes\SessionManager;
use App\Classes\Slug;
use App\Classes\Translator;
use App\Classes\UrlManager;

use App\Forum\Controllers\SubscriptionController;

use App\Interfaces\PageInterface;

/**
 * Subscribe/unsubscribe endpoint for thread reply notifications.
 */
class SubscribePage extends PageBase implements PageInterface
{
    private int $threadID = 0;
    private int $page = 1;
    private string $action = '';
    private array $thread = [];

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->forumDesc = Translator::Get('thread.subscribe');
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
                $this->JsonError(Translator::Get('common.request_failed'), 405);

            throw new PageNotFoundException();
        }

        if (count($this->forumData->actionParameters) !== 1)
        {
            if (Request::IsAjax())
                $this->JsonError(Translator::Get('common.request_failed'), 404);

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
                $this->JsonError(Translator::Get('common.request_failed'), 404);

            throw new PageNotFoundException();
        }

        $this->thread = $this->database->Query('SELECT t.id, t.thread_title, t.forum_id, t.subforum_id,
                f.is_locked AS forum_locked, sf.is_locked AS subforum_locked
            FROM bit_threads AS t
            JOIN bit_forums AS f ON f.id = t.forum_id
            LEFT JOIN bit_subforums AS sf ON sf.id = t.subforum_id
            WHERE t.id = ?', $this->threadID)->FetchArray();

        if (empty($this->thread))
        {
            if (Request::IsAjax())
                $this->JsonError(Translator::Get('common.request_failed'), 404);

            throw new PageNotFoundException();
        }

        $locked = (int) $this->thread['forum_locked'] === 1 || (int) ($this->thread['subforum_locked'] ?? 0) === 1;
        if ($locked && !SessionManager::HasPermission(Permissions::VIEWING_FORUM_LOCKED))
        {
            if (Request::IsAjax())
                $this->JsonError(Translator::Get('common.permission_denied'), 403);

            $this->Forbidden();
        }

        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
        {
            if (Request::IsAjax())
                $this->JsonError(Translator::Get('auth.invalid_request'), 403);

            $this->Forbidden();
        }

        $userID = SessionManager::UserId();

        if ($this->action === 'subscribe')
        {
            SubscriptionController::Subscribe($this->database, $userID, $this->threadID);
            $subscribed = true;
        }
        elseif ($this->action === 'unsubscribe')
        {
            SubscriptionController::Unsubscribe($this->database, $userID, $this->threadID);
            $subscribed = false;
        }
        else
        {
            if (Request::IsAjax())
                $this->JsonError(Translator::Get('common.request_failed'), 400);

            throw new PageNotFoundException();
        }

        if (Request::IsAjax())
            Response::Json([
                'ok' => true,
                'subscribed' => $subscribed,
                'action' => $subscribed ? 'unsubscribe' : 'subscribe',
                'label' => Translator::Get($subscribed ? 'thread.subscribed' : 'thread.subscribe'),
                'icon' => $subscribed ? 'ti-bell-check' : 'ti-bell-plus',
                'active' => $subscribed,
                'message' => Translator::Get($subscribed ? 'thread.subscribe_success' : 'thread.unsubscribe_success'),
            ]);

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
