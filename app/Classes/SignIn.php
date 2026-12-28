<?php

declare(strict_types=1);

namespace App\Classes;

use App\Classes\Mods\ModManager;
use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\TwoFactorController;

/**
 * Last part of signing in, shared by the password, provider, and activation
 * logins: the two-factor step and the actual session.
 */
final class SignIn
{
    private const PENDING = 'bb_two_factor_login';

    /** How long the second step may take. */
    private const PENDING_LIFETIME = 600;

    /**
     * Send accounts with two-factor authentication to the code page. The member
     * stays signed out until the code is accepted. Returns for other accounts.
     */
    public static function RequireSecondStep(Database $db, array $account, string $provider = ''): void
    {
        if (!TwoFactorController::IsEnabled($db, (int) $account['id']))
            return;

        session_regenerate_id(true);
        SessionManager::Put(self::PENDING, [
            'user_id' => (int) $account['id'],
            'password' => self::Fingerprint($account),
            'provider' => $provider,
            'time' => time(),
        ]);

        UrlManager::Redirect(UrlManager::GetPath() . 'twofactor');
    }

    /**
     * Account waiting for its second step with the provider it came from, or
     * null when there is none, it expired, or the password changed meanwhile.
     *
     * @return array{account: array<string, mixed>, provider: string}|null
     */
    public static function Pending(Database $db): ?array
    {
        $pending = SessionManager::Get(self::PENDING);

        if (!is_array($pending))
            return null;

        $account = time() - $pending['time'] < self::PENDING_LIFETIME
            ? $db->Query('SELECT a.*, COALESCE(r.rank_flags, 0) AS permissions FROM bit_accounts AS a
                LEFT JOIN bit_ranks AS r ON r.id = a.rank_id WHERE a.id = ? LIMIT 1', $pending['user_id'])->FetchArray()
            : [];

        if (empty($account)
            || (int) ($account['is_system'] ?? 0) === 1
            || !hash_equals($pending['password'], self::Fingerprint($account))
            || !TwoFactorController::IsEnabled($db, (int) $account['id']))
        {
            self::ForgetPending();
            return null;
        }

        return ['account' => $account, 'provider' => $pending['provider']];
    }

    public static function ForgetPending(): void
    {
        SessionManager::Forget(self::PENDING);
    }

    /**
     * Open the session, record the login, and tell the mods.
     */
    public static function Complete(Database $db, array $account, string $provider = ''): void
    {
        self::ForgetPending();
        SessionManager::Login($account);
        AccountController::RecordLogin($db, (int) $account['id']);

        $event = [
            'user_id' => (int) $account['id'],
            'username' => (string) $account['username'],
            'email' => (string) $account['email'],
        ];

        if ($provider !== '')
            $event['provider'] = $provider;

        ModManager::Dispatch('user.login', $event);
    }

    private static function Fingerprint(array $account): string
    {
        return hash('sha256', (string) $account['pass']);
    }
}
