<?php

declare(strict_types=1);

namespace App\Forum\Pages;

use Throwable;

use App\Classes\Database;
use App\Classes\Timezone;
use App\Classes\ForbiddenException;
use App\Classes\PageBase;
use App\Classes\PageNotFoundException;
use App\Classes\Permissions;
use App\Classes\Mods\ModManager;
use App\Classes\RelativeTime;
use App\Classes\Request;
use App\Classes\Response;
use App\Classes\Router;
use App\Classes\SessionManager;
use App\Classes\Slug;
use App\Classes\Template;
use App\Classes\Text;
use App\Classes\Translator;
use App\Classes\UrlManager;
use App\Classes\UsernameUtils;

use App\Forum\Controllers\ContentController;
use App\Forum\Controllers\ReportController;
use App\Forum\Controllers\AuditController;
use App\Forum\Widgets\PaginationWidget;

use App\Interfaces\PageInterface;

class ReportsPage extends PageBase implements PageInterface
{
    private const STATUS_LABELS = [
        'open' => 'reports.status_open',
        'resolved' => 'reports.status_resolved',
        'dismissed' => 'reports.status_dismissed',
        'all' => 'reports.status_all',
    ];

    private int $page = 1;
    private int $maximumResults = 20;
    private string $status = 'open';
    private int $total = 0;
    private array $counts = [];
    private string $reports = '';
    private string $error = '';

    public function __construct(Database $db, object $data)
    {
        parent::__construct($db, $data);
        $this->forumDesc = Translator::Get('reports.page_title');
        $this->UrlHandler();
    }

    private function Forbidden(): void
    {
        throw new ForbiddenException();
    }

    private function UrlHandler(): void
    {
        if (!SessionManager::IsLogged())
            UrlManager::Redirect($this->serverPath . 'login');

        if (!SessionManager::HasPermission(Permissions::VIEWING_REPORTS))
            $this->Forbidden();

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

        $status = Request::Input('status', Request::Input('status_filter', 'open'));

        if (array_key_exists($status, self::STATUS_LABELS))
            $this->status = $status;

        if (Request::IsPost())
            $this->HandleSubmission();

        $this->canonicalUrl = $this->serverPath . 'reports/page/' . $this->page . ($this->status !== 'open' ? '?status=' . $this->status : '');
    }

    private function SubmissionError(string $message, int $status = 422): void
    {
        if (Request::IsAjax())
            Response::Json(['ok' => false, 'message' => $message], $status);

        $this->error = $message;
    }

    private function SummaryFor(string $status, int $total): string
    {
        if ($status === 'all')
            return $total === 1
                ? Translator::Get('reports.summary_all_one')
                : Translator::Get('reports.summary_all_other', ['count' => $total]);

        $statusLabel = Translator::Get(self::STATUS_LABELS[$status]);

        return $total === 1
            ? Translator::Get('reports.summary_status_one', ['status' => $statusLabel])
            : Translator::Get('reports.summary_status_other', ['count' => $total, 'status' => $statusLabel]);
    }

    private function HandleSubmission(): void
    {
        $isAjax = Request::IsAjax();

        if (!SessionManager::ValidateCsrfToken(Request::CsrfToken()))
        {
            $this->SubmissionError(Translator::Get('reports.invalid_request'), 403);
            return;
        }

        $reportID = Request::PostInt('report_id', 0) ?? 0;
        $decision = Request::Post('decision');
        $note = Request::Post('note');
        $filter = Request::Post('status_filter', 'open');
        $page = max(1, Request::PostInt('page', 1) ?? 1);

        if (!array_key_exists($filter, self::STATUS_LABELS))
            $filter = 'open';

        if ($reportID <= 0 || !in_array($decision, ['resolved', 'dismissed'], true))
        {
            $this->SubmissionError(Translator::Get('reports.invalid_action'), 422);
            return;
        }

        if (mb_strlen($note) > 1000)
        {
            $this->SubmissionError(Translator::Get('reports.note_too_long'), 422);
            return;
        }

        $report = ReportController::GetByID($this->database, $reportID);
        if (empty($report) || $report['status'] !== 'open')
        {
            $this->SubmissionError(Translator::Get('reports.not_open'), 409);
            return;
        }

        try
        {
            ReportController::Resolve(
                $this->database,
                $reportID,
                SessionManager::UserId(),
                $decision,
                $note
            );

            ModManager::Dispatch('report.resolved', [
                'report_id' => $reportID,
                'resolver_id' => SessionManager::UserId(),
                'status' => $decision,
            ]);

            AuditController::Log(
                $this->database,
                $decision === 'resolved' ? 'report.resolved' : 'report.dismissed',
                Translator::Get($decision === 'resolved' ? 'audit_log.report_resolved' : 'audit_log.report_dismissed', [
                    'id' => $reportID,
                    'thread' => (int) $report['thread_id'],
                ]),
                'report',
                $reportID
            );

            if ($isAjax)
            {
                $counts = ReportController::CountsByStatus($this->database);
                $total = ReportController::CountReports($this->database, $filter);
                $statusLabel = Translator::Get(self::STATUS_LABELS[$decision]);
                $resolver = (string) SessionManager::UserValue('username', '');
                $resolution = Translator::Get(
                    $decision === 'resolved' ? 'reports.resolved_by' : 'reports.dismissed_by',
                    ['user' => $resolver]
                ) . ' ' . RelativeTime::Convert(Timezone::StorageNow());

                $empty = new Template('reports', 'empty');
                $empty->AddEscapedEntry('{status}', Translator::Get(self::STATUS_LABELS[$filter]));

                Response::Json([
                    'ok' => true,
                    'message' => Translator::Get($decision === 'resolved' ? 'reports.resolved_success' : 'reports.dismissed_success'),
                    'report_id' => $reportID,
                    'status' => $decision,
                    'status_class' => 'is-' . $decision,
                    'status_label' => $statusLabel,
                    'resolution' => $resolution,
                    'note' => $note,
                    'filter' => $filter,
                    'remove' => $filter === 'open' || ($filter !== 'all' && $filter !== $decision),
                    'counts' => $counts,
                    'summary' => $this->SummaryFor($filter, $total),
                    'empty_html' => $empty->template,
                ]);
            }

            UrlManager::Redirect($this->serverPath . 'reports/page/' . $page . '?status=' . $filter);
        }
        catch (Throwable $e)
        {
            error_log('BitBoard report update failed: ' . $e->getMessage());

            if ($isAjax)
                Response::Json(['ok' => false, 'message' => Translator::Get('reports.update_failed')], 500);

            $this->error = Translator::Get('reports.update_failed');
        }
    }

    private function BuildTabs(): string
    {
        $tabs = '';

        foreach (self::STATUS_LABELS as $value => $labelKey)
        {
            $count = (int) ($this->counts[$value] ?? 0);
            $active = $this->status === $value ? ' is-active' : '';
            $tabs .= '<a class="report-tab' . $active . '" data-status="' . Template::Escape($value) . '" href="'
                . $this->serverPath . 'reports/page/1?status=' . $value . '">'
                . Template::Escape(Translator::Get($labelKey))
                . '<span class="report-tab-count">' . $count . '</span></a>';
        }

        return $tabs;
    }

    private function BuildTargetUrl(array $report): string
    {
        if ((int) $report['post_id'] > 0)
        {
            $page = ContentController::PostPageNumber($this->database, [
                'thread_id' => (int) $report['thread_id'],
                'post_timestamp' => $report['post_timestamp'],
                'id' => (int) $report['post_id'],
            ]);

            return UrlManager::ThreadUrl(
                (int) $report['thread_id'],
                Slug::FromTitle($report['thread_title']),
                $page
            ) . '#post-' . (int) $report['post_id'];
        }

        return UrlManager::ThreadUrl(
            (int) $report['thread_id'],
            Slug::FromTitle($report['thread_title']),
            1
        );
    }

    private function BuildActions(array $report): string
    {
        if ($report['status'] !== 'open')
            return '';

        $template = new Template('reports', 'actions');
        $template->AddEscapedEntry('{report_id}', $report['id']);
        $template->AddEscapedEntry('{page}', $this->page);
        $template->AddEscapedEntry('{status_filter}', $this->status);
        $template->AddEscapedEntry('{csrf_token}', SessionManager::CsrfToken());
        $template->Replace();

        return $template->template;
    }

    private function BuildResolution(array $report): string
    {
        if ($report['status'] === 'open')
            return '';

        $by = $report['resolver_name'] ?? '';
        $time = $report['resolved_at'] ? RelativeTime::Convert($report['resolved_at']) : '';
        $label = $report['status'] === 'resolved'
            ? Translator::Get('reports.status_resolved')
            : Translator::Get('reports.status_dismissed');

        if ($by !== '')
        {
            $label = Translator::Get(
                $report['status'] === 'resolved' ? 'reports.resolved_by' : 'reports.dismissed_by',
                ['user' => $by]
            );
        }

        return $label . ($time !== '' ? ' ' . $time : '');
    }

    private function FetchReports(): void
    {
        $this->counts = ReportController::CountsByStatus($this->database);
        $this->total = ReportController::CountReports($this->database, $this->status);

        if ($this->total <= 0)
        {
            $empty = new Template('reports', 'empty');
            $empty->AddEscapedEntry('{status}', Translator::Get(self::STATUS_LABELS[$this->status]));
            $this->reports = $empty->template;

            return;
        }

        $totalPages = max(1, (int) ceil($this->total / $this->maximumResults));

        if ($this->page > $totalPages)
            UrlManager::Redirect($this->serverPath . 'reports/page/' . $totalPages . '?status=' . $this->status);

        $rows = ReportController::GetReports(
            $this->database,
            $this->status,
            ($this->page - 1) * $this->maximumResults,
            $this->maximumResults
        );

        foreach ($rows as $report)
        {
            $reason = Translator::Get('reports.reason_' . $report['reason']);
            $statusLabel = Translator::Get(self::STATUS_LABELS[$report['status']] ?? 'reports.status_open');
            $targetTitle = $report['thread_title'];
            $excerpt = '';

            if ((int) $report['post_id'] > 0)
            {
                $excerpt = Text::Excerpt((string) $report['post_content'], 180);
                if ($report['post_author'])
                    $excerpt = Translator::Get('reports.reply_by', ['author' => $report['post_author']]) . ' ' . $excerpt;
            }

            $item = new Template('reports', 'report');
            $item->AddEscapedEntry('{report_id}', $report['id']);
            $item->AddEscapedEntry('{status_class}', ' is-' . $report['status']);
            $item->AddEscapedEntry('{status_label}', $statusLabel);
            $item->AddEscapedEntry('{target_type}', (int) $report['post_id'] > 0 ? Translator::Get('reports.target_reply') : Translator::Get('reports.target_thread'));
            $item->AddEscapedEntry('{target_url}', $this->BuildTargetUrl($report));
            $item->AddEscapedEntry('{target_title}', $targetTitle);
            $item->AddEscapedEntry('{target_excerpt}', $excerpt);
            $item->AddEntry('{reporter}', UsernameUtils::Format($report['reporter_rank'], $report['reporter_name']));
            $item->AddEscapedEntry('{created}', RelativeTime::Convert($report['created_at']));
            $item->AddEscapedEntry('{reason}', $reason);
            $item->AddEscapedEntry('{details}', $report['details']);
            $item->AddEntry('{actions}', $this->BuildActions($report));
            $item->AddEscapedEntry('{note}', $report['note']);
            $item->AddEscapedEntry('{resolution}', $this->BuildResolution($report));
            $item->Replace();

            $this->reports .= $item->template;
        }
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
        $this->FetchReports();

        $summary = $this->SummaryFor($this->status, $this->total);

        $pagination = new PaginationWidget(
            $this->page,
            $this->total,
            $this->maximumResults,
            'reports/page/',
            ['status' => $this->status]
        );

        $this->template = new Template('reports', 'reports');
        $this->template->AddEntry('{tabs}', $this->BuildTabs());
        $this->template->AddEscapedEntry('{summary}', $summary);
        $this->template->AddEntry('{error}', $this->BuildError());
        $this->template->AddEntry('{reports}', $this->reports);
        $this->template->AddEntry('{pagination}', $this->total > $this->maximumResults ? $pagination->Template->template : '');

        parent::RenderPage('reports');
    }
}

?>
