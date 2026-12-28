<?php

declare(strict_types=1);

namespace App\Forum\Pages\Admin;

use App\Classes\RelativeTime;
use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\UrlManager;
use App\Classes\Template;
use App\Classes\Translator;
use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\AuditController;
use App\Forum\Controllers\BanController;
use App\Forum\Widgets\PaginationWidget;

class BansSection extends AdminSection
{
    public function Handle(): string
    {
        if (($this->forumData->actionParameters[2] ?? '') === 'addresses')
            return (new AddressBansSection($this->context))->Handle();

        if (Request::IsPost())
            $this->HandleBanSubmission();

        return $this->BuildBans();
    }

    /**
     * Tabs shared by the account and address ban lists.
     */
    public static function Tabs(AdminPageContext $context, string $current): string
    {
        $items = '';

        foreach (['' => ['ban_accounts', 'ti-user'], 'addresses' => ['ban_addresses', 'ti-world']] as $key => [$label, $icon])
        {
            $item = new Template('admin/main/settings', 'tab_item');
            $item->AddEscapedEntry('{url}', $context->AdminUrl('bans' . ($key !== '' ? '/' . $key : '')));
            $item->AddEscapedEntry('{label}', Translator::Get('admin.pages.' . $label));
            $item->AddEscapedEntry('{icon}', $icon);
            $item->AddEscapedEntry('{active_class}', $key === $current ? ' is-active' : '');
            $item->AddEntry('{aria_current}', $key === $current ? ' aria-current="page"' : '');
            $item->Replace();
            $items .= $item->template;
        }

        $nav = new Template('admin/main/bans', 'tabs');
        $nav->AddEntry('{items}', $items);
        $nav->Replace();

        return $nav->template;
    }

    public static function StatusOptions(string $status): string
    {
        return AdminUi::Option('all', Translator::Get('admin.status.all_records'), $status === 'all')
            . AdminUi::Option('active', Translator::Get('admin.status.active'), $status === 'active')
            . AdminUi::Option('expired', Translator::Get('admin.status.expired'), $status === 'expired')
            . AdminUi::Option('lifted', Translator::Get('admin.status.lifted'), $status === 'lifted');
    }

    public static function StatusLabel(array $ban): string
    {
        return Translator::Get('admin.status.' . match (BanController::Status($ban))
        {
            'lifted' => 'lifted',
            'expired' => 'expired',
            default => empty($ban['expires_at']) ? 'permanent' : 'active',
        });
    }

    public static function StatusMeta(array $ban): string
    {
        if (BanController::Status($ban) !== 'lifted')
            return '';

        $meta = new Template('admin/main/bans', 'status_meta');
        $meta->AddEscapedEntry('{lifter}', $ban['lifter_name'] ?: Translator::Get('admin.status.deleted_user'));
        $meta->AddEscapedEntry('{lifted_at}', RelativeTime::Convert($ban['lifted_at']));
        $meta->Replace();

        return $meta->template;
    }

    private function HandleBanSubmission(): void
    {
        if (!$this->CsrfValid())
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
        [$actorPosition] = AdminAuthority::ActorAuthority($this->database);

        if (
            (int) $target['id'] !== $currentUserID
            && !AdminAuthority::CanManageUserPosition($actorPosition, (int) $target['rank_position'])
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

        [$actorPosition] = AdminAuthority::ActorAuthority($this->database);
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
            $action = '';

            if (
                $banStatus === 'active'
                && (
                    (int) $ban['user_id'] === $currentUserID
                    || AdminAuthority::CanManageUserPosition($actorPosition, (int) $ban['user_rank_position'])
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
            $row->AddEscapedEntry('{status_label}', self::StatusLabel($ban));
            $row->AddEntry('{status_meta}', self::StatusMeta($ban));
            $row->AddEntry('{action}', $action);
            $row->Replace();
            $rows .= $row->template;
        }

        if ($rows === '')
            $rows = (new Template('admin/main/bans', 'empty'))->template;

        $pagination = '';

        if ($totalPages > 1)
        {
            $widget = new PaginationWidget($page, $total, $perPage, $this->adminPath . '/bans/page/', $filterParameters);
            $pagination = $widget->Template->template;
        }

        $content = new Template('admin/main', 'bans');
        $content->AddEntry('{tabs}', self::Tabs($this->context, ''));
        $content->AddEntry('{status_options}', self::StatusOptions($status));
        $content->AddEscapedEntry('{total_label}', AdminUi::CountLabel($total, 'ban record'));
        $content->AddEntry('{pagination}', $pagination);
        $content->AddEntry('{rows}', $rows);
        $content->Replace();

        return $content->template;
    }
}

?>
