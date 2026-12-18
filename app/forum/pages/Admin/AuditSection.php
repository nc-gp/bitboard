<?php

declare(strict_types=1);

namespace App\Forum\Pages\Admin;

use App\Classes\RelativeTime;
use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\UrlManager;
use App\Classes\Template;
use App\Classes\Timezone;
use App\Classes\Translator;
use App\Forum\Controllers\AuditController;
use App\Forum\Widgets\PaginationWidget;
use Throwable;

class AuditSection extends AdminSection
{
    public function HandleRoute(): void
    {
        if (($this->forumData->actionParameters[2] ?? '') === 'export')
            $this->ExportAudit();
    }

    public function Handle(): string
    {
        if (Request::IsPost())
            $this->HandleAuditSubmission();

        return $this->BuildAudit();
    }

    private function HandleAuditSubmission(): void
    {
        if (!$this->CsrfValid())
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

        $actionOptions = AdminUi::Option('0', Translator::Get('admin.status.all_actions'), $event === '');

        foreach (AuditController::GetActions($this->database) as $entry)
        {
            $key = (string) $entry['action'];
            $actionOptions .= AdminUi::Option($key, AuditController::Label($key), $key === $event);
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
        $content->AddEscapedEntry('{total_label}', AdminUi::CountLabel($total, 'entry'));
        $content->AddEntry('{pagination}', $pagination);
        $content->AddEscapedEntry('{export_url}', $exportUrl);
        $content->AddEntry('{rows}', $rows);
        $content->Replace();

        return $content->template;
    }
}

?>
