<?php

declare(strict_types=1);

namespace App\Forum\Structs;

use App\Classes\Database;
use App\Classes\Permissions;
use App\Classes\SessionManager;
use App\Classes\Struct;
use App\Forum\Controllers\AccountController;

class AccountStruct extends Struct
{
    /**
     * @var int The unique identifier of the user account.
     */
    public int $id = 0;

    /**
     * @var string The name associated with the user account.
     */
    public string $username = '';

    /**
     * @var string The hashed password of the user account.
     */
    public string $pass = '';

    /**
     * @var string The email address of the user account.
     */
    public string $email = '';

    /**
     * @var string|null The path to the avatar associated with the user account.
     */
    public ?string $avatar = null;

    /**
     * @var string The registration date of the user account.
     */
    public string $reg_date = '';

    /**
     * @var int The reputation score of the user account.
     */
    public int $reputation = 0;

    /**
     * @var string|null The last known IP address of the user account.
     */
    public ?string $last_ip = null;

    /**
     * @var string The timestamp of the last activity of the user account.
     */
    public string $last_active = '';

    /**
     * @var string The timestamp of the last login of the user account.
     */
    public string $last_login = '';

    /**
     * @var int The identifier of the user's rank.
     */
    public int $rank_id = 0;

    /**
     * @var int The bitmask of permissions.
     * Note: Can be 0.
     */
    public int $permissions = 0;

    /**
     * @var string The member's preferred locale, or empty to follow the site default.
     */
    public string $locale = '';

    /**
     * @var string The member's preferred timezone, or empty to follow the site default.
     */
    public string $timezone = '';

    /**
     * @var int Whether replies and new subscribed threads create notifications.
     */
    public int $notify_replies = 1;

    /**
     * @var int Whether mentions create notifications.
     */
    public int $notify_mentions = 1;

    /**
     * @var int Whether reactions create notifications.
     */
    public int $notify_reactions = 1;

    /**
     * @var int Whether two-factor authentication is on.
     */
    public int $two_factor_enabled = 0;

    /**
     * @var int Whether the rank requires two-factor authentication.
     */
    public int $two_factor_required = 0;

    /**
     * Whether the member must set up two-factor authentication before going on.
     */
    public function NeedsTwoFactorSetup(): bool
    {
        return $this->two_factor_required === 1 && $this->two_factor_enabled === 0;
    }

    /**
     * Check if the user has a specific permission.
     *
     * @param int $permission The permission to check.
     * @return bool Returns true if the user has the specified permission, otherwise false.
     */
    public function HasPermission(int $permission): bool
    {
        return Permissions::hasPermission($this->permissions, $permission);
    }

    /**
     * Update the user account's data, including permissions, from the database.
     *
     * Returns false when the account no longer exists or its password changed
     * elsewhere (for example in another session), so the caller can invalidate
     * the stale session. Pass $allowPasswordChange only after the current
     * session itself changed the password.
     *
     * @param Database $db The database connection.
     * @param bool $allowPasswordChange Skip the password fingerprint check.
     */
    public function Update(Database $db, bool $allowPasswordChange = false): bool
    {
        $account = AccountController::GetForSession($db, $this->id);

        if (empty($account))
            return false;

        if (!$allowPasswordChange && !hash_equals((string) ($account['pass'] ?? ''), $this->pass))
            return false;

        SessionManager::Set($account);

        return true;
    }
}

?>
