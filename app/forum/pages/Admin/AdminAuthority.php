<?php

declare(strict_types=1);

namespace App\Forum\Pages\Admin;

use App\Classes\Database;
use App\Classes\Permissions;
use App\Classes\Request;
use App\Classes\SessionManager;
use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\RankController;

/**
 * Rank and user hierarchy rules shared by admin sections.
 */
class AdminAuthority
{
    public static function ActorAuthority(Database $database): array
    {
        $rank = RankController::GetByID($database, (int) SessionManager::UserValue('rank_id', 0));
        $position = (int) ($rank['rank_position'] ?? 0);
        $maximum = RankController::MaxPosition($database);

        return [$position, $position >= $maximum];
    }

    public static function CanManageRankPosition(int $actorPosition, int $targetPosition, bool $actorIsTop): bool
    {
        return $targetPosition < $actorPosition || ($actorIsTop && $targetPosition <= $actorPosition);
    }

    public static function CanManageUserPosition(int $actorPosition, int $targetPosition): bool
    {
        return $targetPosition <= $actorPosition;
    }

    public static function PostedPermissions(): int
    {
        $valid = [];
        foreach (Permissions::GROUPS as $permissions)
            foreach (array_keys($permissions) as $permission)
                $valid[$permission] = true;

        $flags = 0;

        $permissions = Request::PostArray('permissions');

        if (!empty($permissions))
        {
            foreach ($permissions as $value)
            {
                if (!is_string($value) || !ctype_digit($value))
                    continue;

                $permission = (int) $value;
                if (isset($valid[$permission]))
                    $flags |= $permission;
            }
        }

        return $flags;
    }

    public static function WouldRemoveLastAdmin(Database $database, array $user): bool
    {
        if (((int) $user['rank_flags'] & Permissions::ADMIN_PANEL_ACCESS) === 0)
            return false;

        return AccountController::CountWithAdminAccessExcept($database, (int) $user['id']) === 0;
    }
}

?>
