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
use App\Classes\Translator;
use App\Classes\UrlManager;

use App\Forum\Controllers\ForumSubscriptionController;

use App\Interfaces\PageInterface;

/**
 * Subscribe/unsubscribe endpoint for forum and subforum watch notifications.
 */
class WatchPage extends PageBase implements PageInterface
{
    private int $forumID = 0;
    private int $subforumID = -1;
    private int $page = 1;
    private string $action = '';
    private array $forum = [];
    private array $subforum = [];

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->forumDesc = Translator::Get('forum.watch_forum');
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

        $this->forumID = Request::PostInt('forum', 0) ?? 0;
        $subforum = Request::Post('subforum');
        $this->subforumID = preg_match('/^-?\d+$/', $subforum) ? (int) $subforum : -1;
        $this->page = max(1, Request::PostInt('page', 1) ?? 1);
        $this->action = Request::Post('action');

        if ($this->forumID <= 0)
        {
            if (Request::IsAjax())
                $this->JsonError(Translator::Get('common.request_failed'), 404);

            throw new PageNotFoundException();
        }

        $this->forum = $this->database->Query('SELECT id, forum_name, is_locked
            FROM bit_forums WHERE id = ?', $this->forumID)->FetchArray();

        if (empty($this->forum))
        {
            if (Request::IsAjax())
                $this->JsonError(Translator::Get('common.request_failed'), 404);

            throw new PageNotFoundException();
        }

        $locked = (int) $this->forum['is_locked'] === 1;

        if ($this->subforumID > 0)
        {
            $this->subforum = $this->database->Query('SELECT id, forum_id, subforum_name, is_locked
                FROM bit_subforums WHERE id = ? AND forum_id = ?',
                $this->subforumID, $this->forumID)->FetchArray();

            if (empty($this->subforum))
            {
                if (Request::IsAjax())
                    $this->JsonError(Translator::Get('common.request_failed'), 404);

                throw new PageNotFoundException();
            }

            $locked = $locked || (int) $this->subforum['is_locked'] === 1;
        }
        else
        {
            $this->subforumID = -1;
        }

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
            ForumSubscriptionController::Watch($this->database, $userID, $this->forumID, $this->subforumID);
            $watching = true;
        }
        elseif ($this->action === 'unsubscribe')
        {
            ForumSubscriptionController::Unwatch($this->database, $userID, $this->forumID, $this->subforumID);
            $watching = false;
        }
        else
        {
            if (Request::IsAjax())
                $this->JsonError(Translator::Get('common.request_failed'), 400);

            throw new PageNotFoundException();
        }

        if (Request::IsAjax())
        {
            $watchLabel = $this->subforumID > 0 ? 'forum.watch_subforum' : 'forum.watch_forum';

            Response::Json([
                'ok' => true,
                'watching' => $watching,
                'action' => $watching ? 'unsubscribe' : 'subscribe',
                'label' => Translator::Get($watching ? 'forum.watching' : $watchLabel),
                'icon' => $watching ? 'ti-bell-check' : 'ti-bell-plus',
                'active' => $watching,
                'message' => Translator::Get($watching ? 'forum.watch_success' : 'forum.unwatch_success'),
            ]);
        }

        $target = $this->subforumID > 0
            ? 'subforum/' . $this->subforumID
            : 'forum/' . $this->forumID;

        UrlManager::Redirect($this->serverPath . $target . '/page/' . $this->page);
    }

    public function Do(): void
    {
        // The endpoint responds during construction.
    }
}

?>
