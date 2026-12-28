<?php

declare(strict_types=1);

namespace App\Forum\Pages\Admin;

use App\Classes\Permissions;
use App\Classes\Request;
use App\Classes\SessionManager;
use App\Classes\UrlManager;
use App\Classes\Template;
use App\Classes\Translator;
use App\Forum\Controllers\AuditController;
use App\Forum\Controllers\PendingPostController;
use App\Forum\Controllers\RankController;
use Throwable;

class RanksSection extends AdminSection
{
    public function Handle(): string
    {
        if (Request::IsPost())
            $this->HandleRankSubmission();

        return $this->BuildRanks();
    }

    private function HandleRankSubmission(): void
    {
        if (!$this->CsrfValid())
        {
            $this->AdminError(Translator::Get('admin.errors.invalid_request'));
            return;
        }

        $action = $this->PostedString('action');
        $rankID = $this->PostedID('rank_id');

        if (!in_array($action, ['create', 'edit', 'delete'], true))
        {
            $this->AdminError(Translator::Get('admin.errors.invalid_rank_action'));
            return;
        }

        try
        {
            [$actorPosition, $actorIsTop] = AdminAuthority::ActorAuthority($this->database);
            $existing = $rankID > 0 ? RankController::GetByID($this->database, $rankID) : [];

            if ($action === 'delete')
            {
                if ($rankID <= 0 || empty($existing))
                {
                    $this->AdminError(Translator::Get('admin.errors.rank_not_found'));
                    return;
                }

                if (!AdminAuthority::CanManageRankPosition($actorPosition, (int) $existing['rank_position'], $actorIsTop))
                {
                    $this->AdminError(Translator::Get('admin.errors.rank_manage_own'));
                    return;
                }

                $builtIn = RankController::IsBuiltIn((string) $existing['rank_name']);

                if ($builtIn && !$actorIsTop)
                {
                    $this->AdminError(Translator::Get('admin.errors.rank_builtin_top'));
                    return;
                }

                if ($builtIn)
                {
                    $this->AdminError(Translator::Get('admin.errors.rank_builtin_delete'));
                    return;
                }

                if (RankController::CountUsers($this->database, $rankID) > 0)
                {
                    $this->AdminError(Translator::Get('admin.errors.rank_in_use'));
                    return;
                }

                RankController::Delete($this->database, $rankID);
                AuditController::Log(
                    $this->database,
                    'rank.delete',
                    Translator::Get('audit_log.rank_deleted', ['name' => $existing['rank_name'], 'position' => (int) $existing['rank_position']]),
                    'rank',
                    $rankID
                );
                UrlManager::Redirect($this->AdminUrl('ranks'));
            }

            if ($action === 'edit' && empty($existing))
            {
                $this->AdminError(Translator::Get('admin.errors.rank_not_found'));
                return;
            }

            if ($action === 'edit' && !AdminAuthority::CanManageRankPosition($actorPosition, (int) $existing['rank_position'], $actorIsTop))
            {
                $this->AdminError(Translator::Get('admin.errors.rank_manage_own'));
                return;
            }

            if ($action === 'edit' && RankController::IsBuiltIn((string) $existing['rank_name']) && !$actorIsTop)
            {
                $this->AdminError(Translator::Get('admin.errors.rank_builtin_top'));
                return;
            }

            $builtIn = $action === 'edit' && RankController::IsBuiltIn((string) $existing['rank_name']);

            $name = $this->PostedString('rank_name');

            // Built-in rank names are fixed: registration and other pages look
            // them up by name.
            if ($builtIn)
                $name = (string) $existing['rank_name'];

            $format = $this->PostedString('rank_format');
            $flags = AdminAuthority::PostedPermissions();
            $rankPosition = $this->PostedID('rank_position');
            $approvalPosts = ctype_digit(Request::Post('rank_approval_posts', '0')) ? (int) Request::Post('rank_approval_posts', '0') : -1;
            $requireTwoFactor = Request::HasPost('rank_require_two_factor');

            if ($builtIn)
            {
                $rankPosition = (int) $existing['rank_position'];
            }
            else
            {
                if ($rankPosition < 1 || $rankPosition > RankController::MAX_CUSTOM_POSITION)
                {
                    $this->AdminError(Translator::Get('admin.errors.rank_position_range'));
                    return;
                }

                if ($rankPosition >= $actorPosition)
                {
                    $this->AdminError(Translator::Get('admin.errors.rank_position_lower'));
                    return;
                }
            }

            if (mb_strlen($name) < 1 || mb_strlen($name) > 64)
            {
                $this->AdminError(Translator::Get('admin.errors.rank_name_length'));
                return;
            }

            if (mb_strlen($format) < 1 || mb_strlen($format) > 256)
            {
                $this->AdminError(Translator::Get('admin.errors.rank_format_length'));
                return;
            }

            if ($approvalPosts < 0 || $approvalPosts > PendingPostController::MAX_APPROVAL_POSTS)
            {
                $this->AdminError(Translator::Get('admin.errors.rank_approval_range', ['max' => PendingPostController::MAX_APPROVAL_POSTS]));
                return;
            }

            $duplicate = RankController::GetByName($this->database, $name);
            if (!empty($duplicate) && (int) $duplicate['id'] !== $rankID)
            {
                $this->AdminError(Translator::Get('admin.errors.rank_exists'));
                return;
            }

            if ($action === 'edit' && $rankID === (int) SessionManager::UserValue('rank_id', 0))
            {
                $required = Permissions::ADMIN_PANEL_ACCESS | Permissions::MANAGING_ROLES;

                if (($flags & $required) !== $required)
                {
                    $this->AdminError(Translator::Get('admin.errors.rank_self_permissions'));
                    return;
                }
            }

            // Keep the built-in Admin rank as a recovery path even when another
            // custom rank also has administrative permissions.
            if ($action === 'edit' && $rankID === 1)
            {
                $required = Permissions::ADMIN_PANEL_ACCESS | Permissions::MANAGING_ROLES;

                if (($flags & $required) !== $required)
                {
                    $this->AdminError(Translator::Get('admin.errors.rank_admin_permissions'));
                    return;
                }
            }

            if ($action === 'edit')
            {
                RankController::Update($this->database, $rankID, $name, $format, $flags, $rankPosition, $approvalPosts, $requireTwoFactor);
                AuditController::Log(
                    $this->database,
                    'rank.update',
                    Translator::Get('audit_log.rank_updated', ['name' => $name, 'position' => $rankPosition]),
                    'rank',
                    $rankID
                );
            }
            else
            {
                RankController::Create($this->database, $name, $format, $flags, $rankPosition, $approvalPosts, $requireTwoFactor);
                AuditController::Log(
                    $this->database,
                    'rank.create',
                    Translator::Get('audit_log.rank_created', ['name' => $name, 'position' => $rankPosition]),
                    'rank',
                    (int) $this->database->LastInsertID()
                );
            }

            UrlManager::Redirect($this->AdminUrl('ranks'));
        }
        catch (Throwable $e)
        {
            error_log('BitBoard rank update failed: ' . $e->getMessage());
            $this->AdminError(Translator::Get('admin.errors.save_rank_failed'));
        }
    }

    private function BuildPermissionMatrix(int $flags, string $prefix, bool $disabled = false): string
    {
        $groups = '';

        foreach (Permissions::GROUPS as $group => $permissions)
        {
            $items = '';
            $groupKey = match ($group) {
                'Forum access' => 'forum_access',
                'Posting and editing' => 'posting',
                'Moderation' => 'moderation',
                'Administration' => 'administration',
                default => '',
            };
            $groupLabel = $groupKey !== '' ? Translator::Get('admin.permission_groups.' . $groupKey) : $group;

            foreach ($permissions as $permission => $label)
            {
                $id = $prefix . '-' . $permission;
                $item = new Template('admin/main/ranks', 'permission');
                $item->AddEscapedEntry('{id}', $id);
                $item->AddEscapedEntry('{value}', (int) $permission);
                $item->AddEscapedEntry('{label}', Translator::Get('admin.permissions.' . (int) $permission));
                $item->AddEntry('{checked}', (($flags & (int) $permission) !== 0) ? ' checked' : '');
                $item->AddEntry('{disabled}', $disabled ? ' disabled' : '');
                $item->Replace();
                $items .= $item->template;
            }

            $groupTemplate = new Template('admin/main/ranks', 'permission_group');
            $groupTemplate->AddEscapedEntry('{group}', $groupLabel);
            $groupTemplate->AddEntry('{permissions}', $items);
            $groupTemplate->Replace();
            $groups .= $groupTemplate->template;
        }

        $matrix = new Template('admin/main/ranks', 'permission_matrix');
        $matrix->AddEntry('{groups}', $groups);
        $matrix->Replace();

        return $matrix->template;
    }

    private function BuildRankRow(array $rank, int $actorPosition, bool $actorIsTop): string
    {
        $rankID = (int) $rank['id'];
        $flags = (int) $rank['rank_flags'];
        $position = (int) $rank['rank_position'];
        $builtIn = RankController::IsBuiltIn((string) $rank['rank_name']);
        $canManage = AdminAuthority::CanManageRankPosition($actorPosition, $position, $actorIsTop)
            && (!$builtIn || $actorIsTop);

        $permissionCount = 0;
        foreach (Permissions::GROUPS as $permissions)
            foreach ($permissions as $permission => $label)
                if (($flags & (int) $permission) !== 0)
                    $permissionCount++;

        $actions = '';

        if ($canManage)
        {
            $actions .= AdminUi::Button('edit-rank-' . $rankID, Translator::Get('admin.common.save'));

            if (!$builtIn)
                $actions .= AdminUi::Button('delete-rank-' . $rankID, Translator::Get('admin.common.delete'), 'danger-button');
        }

        $row = new Template('admin/main/ranks', 'rank');
        $row->AddEscapedEntry('{rank_id}', $rankID);
        $row->AddEscapedEntry('{rank_name}', $rank['rank_name']);
        $row->AddEscapedEntry('{rank_format}', $rank['rank_format']);
        $row->AddEscapedEntry('{rank_position}', $position);
        $row->AddEscapedEntry('{position_label}', Translator::Get('admin.ranks.position_label', ['position' => $position]));
        $row->AddEscapedEntry('{max_position}', max(1, min(RankController::MAX_CUSTOM_POSITION, $actorPosition - 1)));
        $row->AddEscapedEntry('{approval_posts}', (int) $rank['rank_approval_posts']);
        $row->AddEscapedEntry('{max_approval_posts}', PendingPostController::MAX_APPROVAL_POSTS);
        $row->AddEntry('{two_factor_checked}', (int) $rank['rank_require_two_factor'] === 1 ? ' checked' : '');
        $row->AddEntry('{disabled}', $canManage ? '' : ' disabled');
        $row->AddEntry('{name_readonly}', $builtIn ? ' readonly' : '');
        $row->AddEntry('{position_readonly}', $builtIn ? ' readonly' : '');
        $row->AddEscapedEntry('{user_label}', AdminUi::CountLabel((int) $rank['user_count'], 'user'));
        $row->AddEscapedEntry('{permission_label}', AdminUi::CountLabel($permissionCount, 'permission'));
        $row->AddEntry('{builtin_badge}', $builtIn ? AdminUi::Badge('admin-rank-builtin', Translator::Get('admin.ranks.builtin')) : '');
        $row->AddEntry('{readonly_badge}', $canManage ? '' : AdminUi::Badge('admin-rank-readonly', Translator::Get('admin.ranks.readonly')));
        $row->AddEntry('{permissions}', $this->BuildPermissionMatrix($flags, 'rank-' . $rankID, !$canManage));
        $row->AddEntry('{actions}', $actions);
        $row->Replace();

        return $row->template;
    }

    private function BuildRanks(): string
    {
        [$actorPosition, $actorIsTop] = AdminAuthority::ActorAuthority($this->database);
        $ranks = RankController::GetAll($this->database);
        $rows = '';

        foreach ($ranks as $rank)
            $rows .= $this->BuildRankRow($rank, $actorPosition, $actorIsTop);

        if ($rows === '')
            $rows = (new Template('admin/main/ranks', 'empty'))->template;

        $maxNewPosition = min(RankController::MAX_CUSTOM_POSITION, $actorPosition - 1);

        if ($maxNewPosition >= 1)
        {
            $create = new Template('admin/main/ranks', 'create');
            $create->AddEscapedEntry('{max_position}', $maxNewPosition);
            $create->AddEscapedEntry('{default_position}', min(10, $maxNewPosition));
            $create->AddEscapedEntry('{max_approval_posts}', PendingPostController::MAX_APPROVAL_POSTS);
            $create->AddEntry('{permissions}', $this->BuildPermissionMatrix(0, 'rank-new'));
            $create->Replace();
            $create = $create->template;
        }
        else
        {
            $create = (new Template('admin/main/ranks', 'no_create'))->template;
        }

        $content = new Template('admin/main', 'ranks');
        $content->AddEscapedEntry('{actor_position}', $actorPosition);
        $content->AddEntry('{create_rank}', $create);
        $content->AddEntry('{ranks}', $rows);
        $content->Replace();

        return $content->template;
    }
}

?>
