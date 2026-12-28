<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use Throwable;

use App\Classes\Database;
use App\Classes\ForbiddenException;
use App\Classes\PageBase;
use App\Classes\PageNotFoundException;
use App\Classes\Permissions;
use App\Classes\RelativeTime;
use App\Classes\Request;
use App\Classes\Response;
use App\Classes\Router;
use App\Classes\SessionManager;
use App\Classes\Template;
use App\Classes\Translator;
use App\Classes\UrlManager;
use App\Classes\UsernameUtils;

use App\Forum\Controllers\AttachmentController;
use App\Forum\Controllers\AuditController;
use App\Forum\Controllers\PendingPostController;
use App\Forum\Widgets\AttachmentWidget;
use App\Forum\Widgets\PaginationWidget;

use App\Interfaces\PageInterface;

/**
 * Staff queue of threads and replies that wait for approval.
 */
class PendingPage extends PageBase implements PageInterface
{
    private const MAX_REASON_LENGTH = 150;

    private int $page = 1;
    private int $maximumResults = 20;
    private int $total = 0;
    private string $items = '';
    private string $error = '';

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->forumDesc = Translator::Get('pending.page_title');
        $this->UrlHandler();
    }

    private function UrlHandler(): void
    {
        if (!SessionManager::IsLogged())
            UrlManager::Redirect($this->serverPath . 'login');

        if (!SessionManager::HasPermission(Permissions::VIEWING_REPORTS))
            throw new ForbiddenException();

        $parameters = $this->forumData->actionParameters;

        if (count($parameters) === 3)
        {
            $page = Router::PageNumber($parameters, 2);

            if ($page === null)
                throw new PageNotFoundException();

            $this->page = $page;
        }
        elseif (count($parameters) !== 1)
            throw new PageNotFoundException();

        if (Request::IsPost())
            $this->HandleSubmission();

        $this->canonicalUrl = $this->serverPath . 'pending/page/' . $this->page;
    }

    private function SubmissionError(string $key, int $status): void
    {
        $message = Translator::Get($key);

        if (Request::IsAjax())
            Response::Json(['ok' => false, 'message' => $message], $status);

        http_response_code($status);
        $this->error = $message;
    }

    private function HandleSubmission(): void
    {
        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
        {
            $this->SubmissionError('reports.invalid_request', 403);
            return;
        }

        $pendingID = Request::PostInt('pending_id', 0) ?? 0;
        $decision = Request::Post('decision');
        $reason = Request::Post('reason');

        if ($pendingID <= 0 || !in_array($decision, ['approve', 'reject'], true))
        {
            $this->SubmissionError('reports.invalid_action', 422);
            return;
        }

        if (mb_strlen($reason) > self::MAX_REASON_LENGTH)
        {
            $this->SubmissionError('pending.reason_too_long', 422);
            return;
        }

        $pending = PendingPostController::GetByID($this->database, $pendingID);

        if (empty($pending))
        {
            $this->SubmissionError('pending.already_handled', 409);
            return;
        }

        if ($decision === 'approve' && !PendingPostController::HasTarget($pending))
        {
            $this->SubmissionError('pending.target_missing', 409);
            return;
        }

        try
        {
            $staffID = SessionManager::UserId();
            $details = ['author' => (string) $pending['username'], 'title' => PendingPostController::Title($pending)];

            if ($decision === 'approve')
            {
                $published = PendingPostController::Approve($this->database, $pending, $staffID);
                $handled = $published !== null;

                if ($handled)
                {
                    $isReply = $published['post_id'] > 0;
                    AuditController::Log(
                        $this->database,
                        'pending.approve',
                        Translator::Get($isReply ? 'audit_log.pending_reply_approved' : 'audit_log.pending_thread_approved', $details),
                        $isReply ? 'post' : 'thread',
                        $isReply ? $published['post_id'] : $published['thread_id']
                    );
                }
            }
            else
            {
                $handled = PendingPostController::Reject($this->database, $pending, $staffID, $reason);

                if ($handled)
                {
                    AuditController::Log(
                        $this->database,
                        'pending.reject',
                        Translator::Get(PendingPostController::IsReply($pending) ? 'audit_log.pending_reply_rejected' : 'audit_log.pending_thread_rejected', $details),
                        'user',
                        (int) $pending['user_id']
                    );
                }
            }
        }
        catch (Throwable $e)
        {
            error_log('BitBoard post approval failed: ' . $e->getMessage());
            $this->SubmissionError('pending.update_failed', 500);
            return;
        }

        if (!$handled)
        {
            $this->SubmissionError('pending.already_handled', 409);
            return;
        }

        if (Request::IsAjax())
        {
            Response::Json([
                'ok' => true,
                'message' => Translator::Get($decision === 'approve' ? 'pending.approved' : 'pending.rejected'),
                'report_id' => $pendingID,
                'remove' => true,
                'summary' => $this->Summary(PendingPostController::Count($this->database)),
                'empty_html' => $this->EmptyState(),
            ]);
        }

        UrlManager::Redirect($this->serverPath . 'pending/page/' . $this->page);
    }

    private function Summary(int $total): string
    {
        return Translator::Get('pending.summary', ['count' => $total]);
    }

    private function EmptyState(): string
    {
        $template = new Template('pending', 'empty');
        $template->Replace();

        return $template->template;
    }

    private function BuildActions(array $pending): string
    {
        $template = new Template('pending', 'actions');
        $template->AddEscapedEntry('{pending_id}', $pending['id']);
        $template->AddEscapedEntry('{page}', $this->page);
        $template->AddEscapedEntry('{max_reason}', self::MAX_REASON_LENGTH);
        $template->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
        $template->AddEntry('{approve_disabled}', PendingPostController::HasTarget($pending) ? '' : ' disabled');
        $template->Replace();

        return $template->template;
    }

    private function BuildItem(array $pending): string
    {
        $isReply = PendingPostController::IsReply($pending);
        $hasTarget = PendingPostController::HasTarget($pending);
        $title = Template::Escape(PendingPostController::Title($pending));
        $files = AttachmentController::GetForPending($this->database, (int) $pending['user_id'], (int) $pending['id']);
        $content = AttachmentController::ResolveInline((string) $pending['content_html'], AttachmentController::Describe($files));

        $location = (string) ($pending['forum_name'] ?? '');

        if ((string) ($pending['subforum_name'] ?? '') !== '')
            $location .= ' / ' . $pending['subforum_name'];

        $notice = '';

        if (!$hasTarget)
            $notice = Translator::Get('pending.target_missing');
        elseif ($isReply && (int) $pending['target_closed'] === 1)
            $notice = Translator::Get('pending.thread_closed');

        $item = new Template('pending', 'item');
        $item->AddEntry('{actions}', $this->BuildActions($pending));
        $item->AddEscapedEntry('{pending_id}', $pending['id']);
        $item->AddEscapedEntry('{type}', Translator::Get($isReply ? 'reports.target_reply' : 'reports.target_thread'));
        $item->AddEscapedEntry('{created}', RelativeTime::Convert($pending['created_at']));
        $item->AddEscapedEntry('{notice}', $notice);
        $item->AddEntry('{author}', UsernameUtils::Format($pending['rank_format'], $pending['username']));
        $item->AddEscapedEntry('{location}', $location);
        // Only a reply has a page to open; a held thread has just its title.
        $item->AddEntry('{target}', $isReply && $hasTarget
            ? '<a class="report-target" href="' . Template::Escape(PendingPostController::TargetUrl($pending)) . '">' . $title . '</a>'
            : '<strong>' . $title . '</strong>');
        $item->AddEntry('{attachments}', AttachmentWidget::Render($files, $content));
        $item->AddEntry('{content}', $content);
        $item->Replace();

        return $item->template;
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

    public function Do(): void
    {
        $this->total = PendingPostController::Count($this->database);
        $totalPages = max(1, (int) ceil($this->total / $this->maximumResults));

        if ($this->page > $totalPages)
            UrlManager::Redirect($this->serverPath . 'pending/page/' . $totalPages);

        foreach (PendingPostController::GetPage($this->database, ($this->page - 1) * $this->maximumResults, $this->maximumResults) as $pending)
            $this->items .= $this->BuildItem($pending);

        $pagination = new PaginationWidget($this->page, $this->total, $this->maximumResults, 'pending/page/');

        $this->template = new Template('pending', 'pending');
        $this->template->AddEscapedEntry('{summary}', $this->Summary($this->total));
        $this->template->AddEntry('{error}', $this->BuildError());
        $this->template->AddEntry('{pagination}', $this->total > $this->maximumResults ? $pagination->Template->template : '');
        $this->template->AddEntry('{items}', $this->items !== '' ? $this->items : $this->EmptyState());

        parent::RenderPage('pending');
    }
}
