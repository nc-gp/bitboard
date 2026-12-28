<?php

declare(strict_types=1);

namespace App\Forum\Pages\Admin;

use App\Classes\Permissions;
use App\Classes\RelativeTime;
use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\UrlManager;
use App\Classes\Template;
use App\Classes\Translator;
use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\AddressBanController;
use App\Forum\Controllers\AuditController;
use App\Forum\Controllers\BanController;
use App\Forum\Controllers\RankController;
use App\Forum\Controllers\TwoFactorController;
use App\Forum\Widgets\PaginationWidget;
use Throwable;

class UsersSection extends AdminSection
{
    public function Handle(): string
    {
        if (Request::IsPost())
            $this->HandleUserSubmission();

        return $this->BuildUsers();
    }

    private function HandleUserSubmission(): void
    {
        if (!$this->CsrfValid())
        {
            $this->AdminError(Translator::Get('admin.errors.invalid_request'));
            return;
        }

        $action = $this->PostedString('action');
        $userID = $this->PostedID('user_id');

        if (!in_array($action, ['edit', 'activate', 'reset_2fa', 'ban', 'unban'], true))
        {
            $this->AdminError(Translator::Get('admin.errors.invalid_user_action'));
            return;
        }

        try
        {
            if ($userID <= 1)
            {
                $this->AdminError(Translator::Get('admin.errors.user_not_found'));
                return;
            }

            $user = AccountController::GetWithRank($this->database, $userID);
            if (empty($user))
            {
                $this->AdminError(Translator::Get('admin.errors.user_not_found'));
                return;
            }

            $currentUserID = SessionManager::UserId();
            [$actorPosition] = AdminAuthority::ActorAuthority($this->database);

            if (
                $userID !== $currentUserID
                && !AdminAuthority::CanManageUserPosition($actorPosition, (int) $user['rank_position'])
            )
            {
                $this->AdminError(Translator::Get('admin.errors.user_manage_own'));
                return;
            }

            if ($action === 'activate')
            {
                if (!AccountController::Activate($this->database, $userID))
                {
                    $this->AdminError(Translator::Get('admin.errors.user_already_active'));
                    return;
                }

                AuditController::Log(
                    $this->database,
                    'user.activate',
                    Translator::Get('audit_log.user_activated', ['name' => $user['username']]),
                    'user',
                    $userID
                );

                UrlManager::Redirect($this->AdminUrl('users'));
            }

            if ($action === 'reset_2fa')
            {
                // Your own second step is changed in account settings, with a code.
                if ($userID === $currentUserID || !TwoFactorController::Disable($this->database, $userID))
                {
                    $this->AdminError(Translator::Get('admin.errors.' . ($userID === $currentUserID ? 'two_factor_self' : 'two_factor_off')));
                    return;
                }

                AuditController::Log(
                    $this->database,
                    'user.reset_2fa',
                    Translator::Get('audit_log.user_reset_2fa', ['name' => $user['username']]),
                    'user',
                    $userID
                );

                UrlManager::Redirect($this->AdminUrl('users'));
            }

            if ($action === 'ban' || $action === 'unban')
            {
                if ($userID === $currentUserID)
                {
                    $this->AdminError(Translator::Get('admin.errors.user_self_ban'));
                    return;
                }

                if ($action === 'ban')
                {
                    $reason = mb_substr($this->PostedString('reason'), 0, 500);
                    $duration = $this->PostedString('duration');
                    $durationDays = ctype_digit($duration) ? (int) $duration : -1;

                    if (mb_strlen($reason) < 3)
                    {
                        $this->AdminError(Translator::Get('admin.errors.ban_reason_required'));
                        return;
                    }

                    if (!array_key_exists($durationDays, BanController::DURATIONS))
                    {
                        $this->AdminError(Translator::Get('admin.errors.ban_length_invalid'));
                        return;
                    }

                    if (BanController::HasActive($this->database, $userID))
                    {
                        $this->AdminError(Translator::Get('admin.errors.user_already_banned'));
                        return;
                    }

                    if (AdminAuthority::WouldRemoveLastAdmin($this->database, $user))
                    {
                        $this->AdminError(Translator::Get('admin.errors.last_admin'));
                        return;
                    }

                    BanController::Create(
                        $this->database,
                        $userID,
                        $currentUserID,
                        $reason,
                        $durationDays
                    );

                    AuditController::Log(
                        $this->database,
                        'user.ban',
                        Translator::Get($durationDays === 0 ? 'audit_log.user_banned_permanently' : 'audit_log.user_banned', [
                            'name' => $user['username'],
                            'duration' => strtolower(BanController::DurationLabel($durationDays)),
                            'reason' => $reason,
                        ]),
                        'user',
                        $userID
                    );

                    foreach (['ban_email' => 'email', 'ban_ip' => 'last_ip'] as $field => $column)
                    {
                        $address = Request::HasPost($field) ? AddressBanController::Parse((string) ($user[$column] ?? '')) : null;
                        $error = $address !== null
                            ? AddressBansSection::Issue($this->database, $address, $reason, $durationDays)
                            : null;

                        // The account ban is already stored, so only report what was skipped.
                        if ($error !== null && $error !== 'address_already_banned')
                            $this->Flash($address['value'] . ': ' . Translator::Get('admin.errors.' . $error), false);
                    }
                }
                else
                {
                    if (!BanController::LiftActiveForUser($this->database, $userID, $currentUserID))
                    {
                        $this->AdminError(Translator::Get('admin.errors.user_not_banned'));
                        return;
                    }

                    AuditController::Log(
                        $this->database,
                        'user.unban',
                        Translator::Get('audit_log.ban_lifted', ['name' => $user['username']]),
                        'user',
                        $userID
                    );
                }

                UrlManager::Redirect($this->AdminUrl('users'));
            }

            $rankID = $this->PostedID('rank_id');
            $rank = $rankID > 0 ? RankController::GetByID($this->database, $rankID) : [];

            if (empty($rank))
            {
                $this->AdminError(Translator::Get('admin.errors.rank_invalid'));
                return;
            }

            if ((int) $rank['rank_position'] > $actorPosition)
            {
                $this->AdminError(Translator::Get('admin.errors.rank_higher'));
                return;
            }

            if ($userID === $currentUserID && $rankID !== (int) $user['rank_id'])
            {
                $this->AdminError(Translator::Get('admin.errors.user_self_rank'));
                return;
            }

            if (
                $rankID !== (int) $user['rank_id']
                && ((int) $rank['rank_flags'] & Permissions::ADMIN_PANEL_ACCESS) === 0
                && AdminAuthority::WouldRemoveLastAdmin($this->database, $user)
            )
            {
                $this->AdminError(Translator::Get('admin.errors.last_admin'));
                return;
            }

            $reputationValue = Request::Post('reputation');

            if ($reputationValue === '' || !preg_match('/^-?\d+$/', $reputationValue))
            {
                $this->AdminError(Translator::Get('admin.errors.reputation_integer'));
                return;
            }

            $reputation = (int) $reputationValue;

            if ($reputation < -999999 || $reputation > 999999)
            {
                $this->AdminError(Translator::Get('admin.errors.reputation_range'));
                return;
            }

            AccountController::SetRank($this->database, $userID, $rankID);
            AccountController::SetReputation($this->database, $userID, $reputation);
            AuditController::Log(
                $this->database,
                'user.update',
                Translator::Get('audit_log.user_updated', [
                    'name' => $user['username'],
                    'rank' => $rank['rank_name'],
                    'reputation' => $reputation,
                ]),
                'user',
                $userID
            );

            UrlManager::Redirect($this->AdminUrl('users'));
        }
        catch (Throwable $e)
        {
            error_log('BitBoard user update failed: ' . $e->getMessage());
            $this->AdminError(Translator::Get('admin.errors.save_user_failed'));
        }
    }

    private function BuildRankOptions(array $ranks, int $selectedID, bool $includeAll = false, ?int $maxPosition = null): string
    {
        $options = $includeAll
            ? AdminUi::Option('0', Translator::Get('admin.users.all_ranks'), $selectedID === 0)
            : '';

        foreach ($ranks as $rank)
        {
            $rankID = (int) $rank['id'];
            $rankPosition = (int) $rank['rank_position'];

            if ($maxPosition !== null && $rankPosition > $maxPosition)
                continue;

            $options .= AdminUi::Option(
                (string) $rankID,
                Translator::Get('admin.users.rank_option', [
                    'name' => $rank['rank_name'],
                    'position' => $rankPosition,
                ]),
                $rankID === $selectedID
            );
        }

        return $options;
    }

    private function BuildDurationOptions(): string
    {
        $options = '';

        foreach (BanController::DURATIONS as $days => $label)
            $options .= AdminUi::Option((string) $days, BanController::DurationLabel((int) $days), $days === 7);

        return $options;
    }

    /**
     * Checkboxes that extend an account ban to the member's email and last IP address.
     */
    private function BuildAddressOptions(array $user): string
    {
        $options = '';

        foreach (['email' => 'ban_email', 'last_ip' => 'ban_ip'] as $column => $name)
        {
            $address = AddressBanController::Parse((string) ($user[$column] ?? ''));

            if ($address === null)
                continue;

            $option = new Template('admin/main/users', 'ban_address');
            $option->AddEntry('{name}', $name);
            $option->AddEscapedEntry('{label}', Translator::Get('admin.pages.' . $name, ['address' => $address['value']]));
            $option->Replace();
            $options .= $option->template;
        }

        return $options;
    }

    private function BuildUserRow(
        array $user,
        array $ranks,
        int $currentUserID,
        int $actorPosition
    ): string
    {
        $userID = (int) $user['id'];
        $activeBan = BanController::GetActiveForUser($this->database, $userID);
        $isBanned = !empty($activeBan);
        $isSelf = $userID === $currentUserID;
        $canManage = $isSelf || AdminAuthority::CanManageUserPosition($actorPosition, (int) $user['rank_position']);
        $assignableRanks = array_values(array_filter(
            $ranks,
            static fn(array $rank): bool => strtolower(trim((string) $rank['rank_name'])) !== 'banned'
        ));

        $rankControl = '';
        $reputationDisabled = '';
        $actions = '';
        $badge = '';
        $banStatus = '';
        $moderationForm = '';
        $banModal = '';

        if (!$canManage)
        {
            $select = new Template('admin/main/users', 'rank_select_disabled');
            $select->AddEntry('{options}', $this->BuildRankOptions($ranks, (int) $user['rank_id']));
            $select->Replace();
            $rankControl = $select->template;
            $reputationDisabled = ' disabled';
            $badge = AdminUi::Badge('admin-user-readonly', Translator::Get('admin.ranks.readonly'));
        }
        elseif ($isSelf)
        {
            $static = new Template('admin/main/users', 'rank_static');
            $static->AddEscapedEntry('{user_id}', $userID);
            $static->AddEscapedEntry('{rank_name}', $user['rank_name']);
            $static->Replace();
            $rankControl = $static->template;
            $actions .= AdminUi::Button('edit-user-' . $userID, Translator::Get('admin.common.save'));
            $badge = AdminUi::Badge('admin-user-self', Translator::Get('admin.users.you'));
        }
        else
        {
            $select = new Template('admin/main/users', 'rank_select');
            $select->AddEntry('{options}', $this->BuildRankOptions($ranks, (int) $user['rank_id'], false, $actorPosition));
            $select->Replace();
            $rankControl = $select->template;
            $actions = AdminUi::Button('edit-user-' . $userID, Translator::Get('admin.common.save'));

            if ($isBanned)
            {
                $actions .= AdminUi::Button('moderate-user-' . $userID, Translator::Get('admin.users.unban'));
            }
            else
            {
                $trigger = new Template('admin/main/users', 'ban_trigger');
                $trigger->AddEscapedEntry('{user_id}', $userID);
                $trigger->Replace();
                $actions .= $trigger->template;

                $modal = new Template('admin/main/users', 'ban_modal');
                $modal->AddEscapedEntry('{user_id}', $userID);
                $modal->AddEscapedEntry('{username}', $user['username']);
                $modal->AddEntry('{duration_options}', $this->BuildDurationOptions());
                $modal->AddEntry('{address_options}', $this->BuildAddressOptions($user));
                $modal->Replace();
                $banModal = $modal->template;
            }
        }

        if ($isBanned)
        {
            $status = new Template('admin/main/users', 'ban_status');
            $status->AddEntry('{status_class}', 'active');
            $status->AddEscapedEntry('{status_label}', empty($activeBan['expires_at'])
                ? Translator::Get('admin.users.permanently_banned')
                : Translator::Get('admin.status.banned_until', ['date' => BanController::ExpiryLabel((string) $activeBan['expires_at'])]));
            $status->AddEscapedEntry('{reason}', $activeBan['reason']);
            $status->AddEscapedEntry('{issued_at}', RelativeTime::Format($activeBan['issued_at'], false));
            $status->AddEscapedEntry('{issuer}', $activeBan['issuer_name'] ?: Translator::Get('admin.status.deleted_user'));
            $status->Replace();
            $banStatus = $status->template;

            if ($canManage && !$isSelf)
            {
                $form = new Template('admin/main/users', 'unban_form');
                $form->AddEscapedEntry('{user_id}', $userID);
                $form->Replace();
                $moderationForm = $form->template;
            }
        }

        if (empty($user['email_verified_at']))
        {
            $badge .= AdminUi::Badge('admin-user-readonly', Translator::Get('admin.users.not_activated'));

            if ($canManage)
            {
                $actions .= AdminUi::Button('activate-user-' . $userID, Translator::Get('admin.users.activate'));
                $form = new Template('admin/main/users', 'activate_form');
                $form->AddEscapedEntry('{user_id}', $userID);
                $form->Replace();
                $moderationForm .= $form->template;
            }
        }

        if ((int) $user['two_factor_enabled'] === 1)
        {
            $badge .= AdminUi::Badge('admin-user-self', Translator::Get('admin.users.two_factor'));

            if ($canManage && !$isSelf)
            {
                $actions .= AdminUi::Button('reset-2fa-user-' . $userID, Translator::Get('admin.users.reset_2fa'));
                $form = new Template('admin/main/users', 'reset_2fa_form');
                $form->AddEscapedEntry('{user_id}', $userID);
                $form->Replace();
                $moderationForm .= $form->template;
            }
        }

        $row = new Template('admin/main/users', 'user');
        $row->AddEscapedEntry('{user_id}', $userID);
        $row->AddEscapedEntry('{username}', $user['username']);
        $row->AddEscapedEntry('{email}', $user['email']);
        $row->AddEscapedEntry('{rank_name}', $user['rank_name']);
        $row->AddEscapedEntry('{reputation}', $user['reputation']);
        $row->AddEscapedEntry('{post_label}', AdminUi::CountLabel((int) $user['post_count'], 'post'));
        $row->AddEscapedEntry('{thread_label}', AdminUi::CountLabel((int) $user['thread_count'], 'thread'));
        $row->AddEscapedEntry('{joined}', RelativeTime::Format($user['reg_date'], false));
        $row->AddEscapedEntry('{last_active}', RelativeTime::Convert($user['last_active']));
        $row->AddEntry('{ban_class}', $isBanned ? ' is-banned' : '');
        $row->AddEntry('{ban_status}', $banStatus);
        $row->AddEntry('{moderation_form}', $moderationForm);
        $row->AddEntry('{ban_modal}', $banModal);
        $row->AddEntry('{rank_control}', $rankControl);
        $row->AddEntry('{reputation_disabled}', $reputationDisabled);
        $row->AddEntry('{actions}', $actions);
        $row->AddEntry('{readonly_badge}', $badge);
        $row->Replace();

        return $row->template;
    }

    private function BuildUsers(): string
    {
        $search = mb_substr(Request::Input('q'), 0, 64);

        $rankFilter = Request::IntInput('rank', 0) ?? 0;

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

        $ranks = RankController::GetAll($this->database);
        $rankIDs = array_map(static fn(array $rank): int => (int) $rank['id'], $ranks);

        if ($rankFilter > 0 && !in_array($rankFilter, $rankIDs, true))
            $rankFilter = 0;

        [$actorPosition] = AdminAuthority::ActorAuthority($this->database);

        $perPage = 20;
        $total = AccountController::CountAdminUsers($this->database, $search, $rankFilter);
        $totalPages = max(1, (int) ceil($total / $perPage));

        $filterParameters = [];
        if ($search !== '')
            $filterParameters['q'] = $search;
        if ($rankFilter > 0)
            $filterParameters['rank'] = $rankFilter;

        $queryString = count($filterParameters) > 0 ? '?' . http_build_query($filterParameters) : '';

        if ($total > 0 && $page > $totalPages)
            UrlManager::Redirect($this->AdminUrl('users/page/' . $totalPages) . $queryString);

        $users = $total > 0
            ? AccountController::GetAdminUsers($this->database, $search, $rankFilter, ($page - 1) * $perPage, $perPage)
            : [];

        $rows = '';
        foreach ($users as $user)
            $rows .= $this->BuildUserRow(
                $user,
                $ranks,
                SessionManager::UserId(),
                $actorPosition
            );

        if ($rows === '')
            $rows = (new Template('admin/main/users', 'empty'))->template;

        $pagination = '';
        if ($totalPages > 1)
        {
            $widget = new PaginationWidget($page, $total, $perPage, $this->adminPath . '/users/page/', $filterParameters);
            $pagination = $widget->Template->template;
        }

        $content = new Template('admin/main', 'users');
        $content->AddEscapedEntry('{search}', $search);
        $content->AddEntry('{rank_filter_options}', $this->BuildRankOptions($ranks, $rankFilter, true));
        $content->AddEscapedEntry('{actor_position}', $actorPosition);
        $content->AddEscapedEntry('{total_label}', AdminUi::CountLabel($total, 'member'));
        $content->AddEntry('{pagination}', $pagination);
        $content->AddEntry('{users}', $rows);
        $content->Replace();

        return $content->template;
    }
}

?>
