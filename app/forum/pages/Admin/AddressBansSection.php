<?php

declare(strict_types=1);

namespace App\Forum\Pages\Admin;

use App\Classes\Database;
use App\Classes\RelativeTime;
use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\Template;
use App\Classes\Translator;
use App\Classes\UrlManager;
use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\AddressBanController;
use App\Forum\Controllers\AuditController;
use App\Forum\Controllers\BanController;
use App\Forum\Widgets\PaginationWidget;

/**
 * Bans on IP addresses, ranges, and email addresses.
 */
class AddressBansSection extends AdminSection
{
    private const PER_PAGE = 20;

    public function Handle(): string
    {
        if (Request::IsPost())
        {
            $error = $this->HandleSubmission();

            if ($error === null)
                UrlManager::Redirect($this->AdminUrl('bans/addresses'));

            $this->AdminError(Translator::Get('admin.errors.' . $error));
        }

        return $this->Build();
    }

    /**
     * @return string|null Error key, or null on success.
     */
    private function HandleSubmission(): ?string
    {
        if (!$this->CsrfValid())
            return 'invalid_request';

        return match ($this->PostedString('action'))
        {
            'ban' => $this->Ban(),
            'lift' => $this->Lift(),
            default => 'invalid_ban_action',
        };
    }

    private function Ban(): ?string
    {
        $address = AddressBanController::Parse($this->PostedString('address'));
        $reason = mb_substr($this->PostedString('reason'), 0, 500);
        $duration = $this->PostedString('duration');

        if ($address === null)
            return 'address_invalid';

        if (mb_strlen($reason) < 3)
            return 'ban_reason_required';

        if (!ctype_digit($duration) || !array_key_exists((int) $duration, BanController::DURATIONS))
            return 'ban_length_invalid';

        return self::Issue($this->database, $address, $reason, (int) $duration);
    }

    /**
     * Check the authority rules, store the ban, and add an audit entry.
     *
     * @param array{type: string, value: string, from: string, to: string} $address
     * @return string|null Error key, or null on success.
     */
    public static function Issue(Database $database, array $address, string $reason, int $durationDays): ?string
    {
        if ($address['type'] === AddressBanController::EMAIL)
        {
            $owner = $database->Query('SELECT id FROM bit_accounts WHERE LOWER(email) = ? LIMIT 1', $address['value'])->FetchArray();

            if (!empty($owner))
            {
                if ((int) $owner['id'] === SessionManager::UserId())
                    return 'address_own';

                $target = AccountController::GetWithRank($database, (int) $owner['id']);
                [$actorPosition] = AdminAuthority::ActorAuthority($database);

                if (!empty($target) && !AdminAuthority::CanManageUserPosition($actorPosition, (int) $target['rank_position']))
                    return 'user_manage_own';
            }
        }
        else
        {
            $current = AddressBanController::Parse(Request::Ip());

            if ($current !== null && $current['from'] >= $address['from'] && $current['to'] <= $address['to'])
                return 'address_own';
        }

        if (AddressBanController::HasActive($database, $address))
            return 'address_already_banned';

        $banID = AddressBanController::Create($database, $address, SessionManager::UserId(), $reason, $durationDays);

        AuditController::Log(
            $database,
            'address.ban',
            Translator::Get($durationDays === 0 ? 'audit_log.address_banned_permanently' : 'audit_log.address_banned', [
                'address' => $address['value'],
                'duration' => strtolower(BanController::DurationLabel($durationDays)),
                'reason' => $reason,
            ]),
            'address_ban',
            $banID
        );

        return null;
    }

    private function Lift(): ?string
    {
        $ban = AddressBanController::GetByID($this->database, $this->PostedID('ban_id'));

        if (empty($ban))
            return 'ban_not_found';

        if (BanController::Status($ban) !== 'active')
            return 'ban_not_active';

        AddressBanController::Lift($this->database, (int) $ban['id'], SessionManager::UserId());

        AuditController::Log(
            $this->database,
            'address.unban',
            Translator::Get('audit_log.address_ban_lifted', ['address' => $ban['ban_value']]),
            'address_ban',
            (int) $ban['id']
        );

        return null;
    }

    private function Build(): string
    {
        $status = Request::Input('status', 'all');
        $status = in_array($status, ['active', 'expired', 'lifted'], true) ? $status : 'all';
        $parameters = $this->forumData->actionParameters;
        $page = ($parameters[3] ?? '') === 'page' && ctype_digit((string) ($parameters[4] ?? '')) ? max(1, (int) $parameters[4]) : 1;

        $total = AddressBanController::Count($this->database, $status);
        $totalPages = max(1, (int) ceil($total / self::PER_PAGE));
        $filter = $status !== 'all' ? ['status' => $status] : [];

        if ($page > $totalPages)
            UrlManager::Redirect($this->AdminUrl('bans/addresses/page/' . $totalPages) . ($filter ? '?' . http_build_query($filter) : ''));

        $rows = '';

        foreach (AddressBanController::GetPage($this->database, $status, ($page - 1) * self::PER_PAGE, self::PER_PAGE) as $ban)
            $rows .= $this->BuildRow($ban);

        $pagination = '';

        if ($totalPages > 1)
            $pagination = (new PaginationWidget($page, $total, self::PER_PAGE, $this->adminPath . '/bans/addresses/page/', $filter))->Template->template;

        $duration = Request::IsPost() ? $this->PostedString('duration') : '30';
        $durations = '';

        foreach (array_keys(BanController::DURATIONS) as $days)
            $durations .= AdminUi::Option((string) $days, BanController::DurationLabel($days), (string) $days === $duration);

        $content = new Template('admin/main', 'address_bans');
        $content->AddEntry('{tabs}', BansSection::Tabs($this->context, 'addresses'));
        $content->AddEscapedEntry('{address}', $this->PostedString('address'));
        $content->AddEscapedEntry('{reason}', $this->PostedString('reason'));
        $content->AddEntry('{duration_options}', $durations);
        $content->AddEntry('{status_options}', BansSection::StatusOptions($status));
        $content->AddEscapedEntry('{total_label}', AdminUi::CountLabel($total, 'ban record'));
        $content->AddEntry('{pagination}', $pagination);
        $content->AddEntry('{rows}', $rows !== '' ? $rows : (new Template('admin/main/bans', 'empty'))->template);
        $content->Replace();

        return $content->template;
    }

    private function BuildRow(array $ban): string
    {
        $status = BanController::Status($ban);
        $action = '';

        if ($status === 'active')
        {
            $lift = new Template('admin/main/address_bans', 'lift_form');
            $lift->AddEscapedEntry('{ban_id}', $ban['id']);
            $lift->Replace();
            $action = $lift->template;
        }

        $row = new Template('admin/main/address_bans', 'row');
        $row->AddEscapedEntry('{address}', $ban['ban_value']);
        $row->AddEscapedEntry('{reason}', $ban['reason']);
        $row->AddEscapedEntry('{issued_at}', RelativeTime::Format($ban['issued_at'], false));
        $row->AddEscapedEntry('{issuer}', $ban['issuer_name'] ?: Translator::Get('admin.status.deleted_user'));
        $row->AddEscapedEntry('{expires_at}', BanController::ExpiryLabel(is_string($ban['expires_at']) ? $ban['expires_at'] : null));
        $row->AddEntry('{status_class}', $status);
        $row->AddEscapedEntry('{status_label}', BansSection::StatusLabel($ban));
        $row->AddEntry('{status_meta}', BansSection::StatusMeta($ban));
        $row->AddEntry('{action}', $action);
        $row->Replace();

        return $row->template;
    }
}
