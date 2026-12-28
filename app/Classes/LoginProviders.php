<?php

declare(strict_types=1);

namespace App\Classes;

use App\Classes\Mods\ModManager;
use App\Forum\Controllers\AccountController;
use App\Forum\Controllers\AddressBanController;
use App\Forum\Controllers\RegistrationController;

/**
 * External login provider extension point.
 *
 * Provider mods describe themselves through the `login.providers` filter and
 * own their OAuth flow (authorization URL, state, PKCE, callback). The core
 * owns everything that touches accounts: the provider-to-account link table,
 * signing a linked member in, and creating a new account from a provider
 * identity. Linking is always explicit: a provider identity is never attached
 * to an existing account just because the email address matches.
 */
final class LoginProviders
{
    public const TABLE = 'bit_login_links';

    /** @var array<int, array{id: string, name: string, icon: string, color: string, login_url: string, link_url: string, unlink_url: string}>|null */
    private static ?array $providers = null;

    public static function CreateTable(Database $db): void
    {
        Schema::CreateTable($db, 'bit_login_links');
    }

    /**
     * Provider definitions registered by enabled mods.
     *
     * Each mod returns its definition through the `login.providers` filter:
     * id (lowercase slug), name, icon (Tabler class, e.g. "ti-brand-discord"),
     * color (optional CSS color), login_url, link_url, and unlink_url.
     *
     * @return array<int, array{id: string, name: string, icon: string, color: string, login_url: string, link_url: string, unlink_url: string}>
     */
    public static function All(): array
    {
        if (self::$providers !== null)
            return self::$providers;

        $raw = ModManager::ApplyFilter('login.providers', []);
        $providers = [];

        foreach (is_array($raw) ? $raw : [] as $provider)
        {
            if (!is_array($provider))
                continue;

            $id = isset($provider['id']) && is_string($provider['id']) ? strtolower(trim($provider['id'])) : '';
            $name = isset($provider['name']) && is_string($provider['name']) ? trim($provider['name']) : '';
            $loginUrl = isset($provider['login_url']) && is_string($provider['login_url']) ? $provider['login_url'] : '';

            if (!self::IsValidId($id) || $name === '' || $loginUrl === '' || isset($providers[$id]))
                continue;

            $icon = isset($provider['icon']) && is_string($provider['icon']) && preg_match('/^ti-[a-z0-9-]+$/', $provider['icon'])
                ? $provider['icon']
                : 'ti-login';
            $color = isset($provider['color']) && is_string($provider['color']) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $provider['color'])
                ? $provider['color']
                : '';

            $providers[$id] = [
                'id' => $id,
                'name' => $name,
                'icon' => $icon,
                'color' => $color,
                'login_url' => $loginUrl,
                'link_url' => isset($provider['link_url']) && is_string($provider['link_url']) ? $provider['link_url'] : '',
                'unlink_url' => isset($provider['unlink_url']) && is_string($provider['unlink_url']) ? $provider['unlink_url'] : '',
            ];
        }

        return self::$providers = array_values($providers);
    }

    public static function IsValidId(string $id): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $id);
    }

    /**
     * Account ID linked to a provider identity, or 0.
     */
    public static function FindUser(Database $db, string $provider, string $providerUserId): int
    {
        $row = $db->Query('SELECT l.user_id FROM ' . self::TABLE . ' l
            INNER JOIN bit_accounts a ON a.id = l.user_id
            WHERE l.provider = ? AND l.provider_user_id = ? LIMIT 1',
            $provider,
            $providerUserId
        )->FetchArray();

        return (int) ($row['user_id'] ?? 0);
    }

    /**
     * @return array<string, array{provider_user_id: string, display_name: string, created_at: string}> Keyed by provider ID.
     */
    public static function LinksForUser(Database $db, int $userId): array
    {
        $rows = $db->Query('SELECT provider, provider_user_id, display_name, created_at FROM ' . self::TABLE . ' WHERE user_id = ?', $userId)->FetchAll();
        $links = [];

        foreach ($rows as $row)
        {
            $links[(string) $row['provider']] = [
                'provider_user_id' => (string) $row['provider_user_id'],
                'display_name' => (string) $row['display_name'],
                'created_at' => (string) $row['created_at'],
            ];
        }

        return $links;
    }

    /**
     * Link a provider identity to an account.
     *
     * @throws LoginProviderException when the identity belongs to another
     *         account or the account already has this provider linked.
     */
    public static function Link(Database $db, string $provider, string $providerUserId, int $userId, string $displayName = ''): void
    {
        if (!self::IsValidId($provider) || $providerUserId === '' || strlen($providerUserId) > 191 || $userId <= 0)
            throw new LoginProviderException(Translator::Get('oauth.link_failed'));

        $owner = self::FindUser($db, $provider, $providerUserId);

        if ($owner !== 0 && $owner !== $userId)
            throw new LoginProviderException(Translator::Get('oauth.identity_taken'));

        if ($owner === $userId)
            return;

        if (isset(self::LinksForUser($db, $userId)[$provider]))
            throw new LoginProviderException(Translator::Get('oauth.already_linked'));

        $displayName = mb_substr(trim($displayName), 0, 100);

        try
        {
            $db->Query('INSERT INTO ' . self::TABLE . ' (provider, provider_user_id, user_id, display_name, created_at) VALUES (?, ?, ?, ?, ?)',
                $provider,
                $providerUserId,
                $userId,
                $displayName,
                Timezone::StorageNow()
            );
        }
        catch (DatabaseException $e)
        {
            // A concurrent request won the unique key.
            throw new LoginProviderException(Translator::Get('oauth.identity_taken'));
        }

        ModManager::Dispatch('user.provider_linked', [
            'user_id' => $userId,
            'provider' => $provider,
            'provider_user_id' => $providerUserId,
        ]);
    }

    public static function Unlink(Database $db, string $provider, int $userId): bool
    {
        $db->Query('DELETE FROM ' . self::TABLE . ' WHERE provider = ? AND user_id = ?', $provider, $userId);
        $removed = $db->AffectedRows() > 0;

        if ($removed)
        {
            ModManager::Dispatch('user.provider_unlinked', [
                'user_id' => $userId,
                'provider' => $provider,
            ]);
        }

        return $removed;
    }

    public static function DeleteForUser(Database $db, int $userId): void
    {
        $db->Query('DELETE FROM ' . self::TABLE . ' WHERE user_id = ?', $userId);
    }

    /**
     * Sign a member in after a provider confirmed their identity.
     *
     * Applies the same account checks as the password login: system accounts
     * cannot sign in and unverified email addresses must be activated first.
     * Bans are enforced on the next request, exactly like password logins.
     *
     * @throws LoginProviderException
     */
    public static function LoginUser(Database $db, int $userId, string $provider): void
    {
        $account = $db->Query('SELECT * FROM bit_accounts WHERE id = ? LIMIT 1', $userId)->FetchArray();

        if (empty($account) || (int) ($account['is_system'] ?? 0) === 1)
            throw new LoginProviderException(Translator::Get('auth.login_invalid'));

        if (empty($account['email_verified_at']))
            throw new LoginProviderException(Translator::Get('oauth.email_not_verified'));

        $rank = $db->Query('SELECT rank_flags FROM bit_ranks WHERE id = ?', $account['rank_id'])->FetchArray();
        $account['permissions'] = $rank['rank_flags'] ?? 0;

        $blocked = AddressBanController::LoginBlock($db, $account, Request::Ip());

        if ($blocked !== null)
            throw new LoginProviderException($blocked);

        SessionManager::Login($account);

        AccountController::RecordLogin($db, $userId);

        ModManager::Dispatch('user.login', [
            'user_id' => (int) $account['id'],
            'username' => (string) $account['username'],
            'email' => (string) $account['email'],
            'provider' => $provider,
        ]);
    }

    /**
     * Create a member account from a provider identity and link it.
     *
     * The provider must have verified the email address; the account is
     * created as verified and with an unusable random password (the member can
     * set one later in account settings). Registration settings apply: closed
     * registration, the per-IP limit, and the email domain policy. An email
     * address that already belongs to an account is refused so the member signs
     * in with their password and links the provider explicitly.
     *
     * When the provider supplies an avatar URL, the image is downloaded and
     * stored using the forum's avatar rules; failures fall back to the default
     * avatar without blocking registration.
     *
     * @throws LoginProviderException
     *
     * @return int The new account ID.
     */
    public static function RegisterUser(
        Database $db,
        object $forumData,
        string $provider,
        string $providerUserId,
        string $preferredUsername,
        string $email,
        string $displayName = '',
        string $avatarUrl = ''
    ): int {
        if (!($forumData->registration_enabled ?? true))
            throw new LoginProviderException(Translator::Get('oauth.registration_closed'));

        $email = trim($email);

        if (!EmailUtils::Validate($email) || mb_strlen($email) > 64)
            throw new LoginProviderException(Translator::Get('oauth.email_required'));

        $blocked = AddressBanController::IpBlock($db, Request::Ip()) ?? AddressBanController::EmailBlock($db, $email);

        if ($blocked !== null)
            throw new LoginProviderException($blocked);

        $emailMode = (string) ($forumData->registration_email_mode ?? 'off');

        if (!array_key_exists($emailMode, RegistrationController::EMAIL_MODES))
            $emailMode = 'off';

        if (!RegistrationController::EmailAllowed($email, $emailMode, (string) ($forumData->registration_email_domains ?? '')))
            throw new LoginProviderException(Translator::Get('auth.email_domain_not_allowed'));

        if (!empty($db->Query('SELECT id FROM bit_accounts WHERE email = ? LIMIT 1', $email)->FetchArray()))
            throw new LoginProviderException(Translator::Get('oauth.email_exists'));

        $ip = Request::Ip();
        $ipLimit = max(1, min(100, (int) ($forumData->registration_ip_limit ?? 5)));

        if (RegistrationController::IsIpBlocked($db, $ip, $ipLimit))
            throw new LoginProviderException(Translator::Get('auth.registration_ip_limit'));

        $rank = $db->Query('SELECT id FROM bit_ranks WHERE rank_name = ? LIMIT 1', 'User')->FetchArray();

        if (empty($rank))
            throw new LoginProviderException(Translator::Get('auth.registration_unavailable'));

        RegistrationController::RecordAttempt($db, $ip);

        $username = self::AvailableUsername($db, $preferredUsername);
        $avatar = $avatarUrl !== '' ? AvatarImporter::FromUrl($avatarUrl, $forumData) : null;

        $db->BeginTransaction();

        try
        {
            AccountController::Create($db, $username, PasswordUtils::GetHash(bin2hex(random_bytes(32))), $email, (int) $rank['id']);
            $userId = (int) $db->LastInsertID();

            if ($avatar !== null && $avatar !== 'default.webp')
                $db->Query('UPDATE bit_accounts SET avatar = ? WHERE id = ?', $avatar, $userId);

            $db->Query('UPDATE bit_accounts SET email_verified_at = ? WHERE id = ?', Timezone::StorageNow(), $userId);
            $db->Query('INSERT INTO ' . self::TABLE . ' (provider, provider_user_id, user_id, display_name, created_at) VALUES (?, ?, ?, ?, ?)',
                $provider,
                $providerUserId,
                $userId,
                mb_substr(trim($displayName), 0, 100),
                Timezone::StorageNow()
            );

            $db->Commit();
        }
        catch (\Throwable $e)
        {
            $db->RollBack();
            AvatarImporter::Delete($avatar);
            error_log('BitBoard provider registration failed: ' . $e->getMessage());
            throw new LoginProviderException(Translator::Get('auth.register_failed'));
        }

        ModManager::Dispatch('user.registered', [
            'user_id' => $userId,
            'username' => $username,
            'email' => $email,
            'provider' => $provider,
        ]);

        return $userId;
    }

    /**
     * Turn a provider name into a free, valid forum username.
     */
    public static function AvailableUsername(Database $db, string $preferred): string
    {
        $base = preg_replace('/[^\p{L}\p{N}_.\- ]+/u', '', $preferred) ?? '';
        $base = trim(preg_replace('/\s+/u', ' ', $base) ?? '');
        $base = mb_substr($base, 0, 26);

        if ($base === '')
            $base = 'member';

        $candidate = $base;
        $suffix = 1;

        while (!UsernameUtils::Validate($candidate)
            || !empty($db->Query('SELECT id FROM bit_accounts WHERE username = ? LIMIT 1', $candidate)->FetchArray()))
        {
            $tail = '_' . $suffix;
            $candidate = mb_substr($base, 0, max(0, 32 - mb_strlen($tail))) . $tail;
            $suffix++;

            if ($suffix > 500)
            {
                $candidate = 'member_' . bin2hex(random_bytes(4));
                break;
            }
        }

        return $candidate;
    }

    /**
     * Buttons for the login and register pages.
     */
    public static function RenderButtons(string $mode): string
    {
        $providers = self::All();

        if ($providers === [])
            return '';

        $buttons = '';

        foreach ($providers as $provider)
        {
            $label = Translator::Get($mode === 'register' ? 'oauth.register_with' : 'oauth.login_with', ['provider' => $provider['name']]);
            $style = $provider['color'] !== '' ? ' style="--provider-color: ' . $provider['color'] . '"' : '';

            $buttons .= '<a class="login-provider" role="button" href="' . self::Escape($provider['login_url']) . '"' . $style . '>'
                . '<i class="ti ' . $provider['icon'] . '" aria-hidden="true"></i><span>' . self::Escape($label) . '</span></a>';
        }

        return '<div class="login-providers">'
            . '<div class="login-providers-divider"><span>' . self::Escape(Translator::Get('oauth.or')) . '</span></div>'
            . '<div class="login-providers-list">' . $buttons . '</div></div>';
    }

    /**
     * "Connected accounts" card for the account settings page.
     */
    public static function RenderSettings(Database $db, int $userId, string $csrf): string
    {
        $providers = self::All();

        if ($providers === [])
            return '';

        $links = self::LinksForUser($db, $userId);
        $rows = '';

        foreach ($providers as $provider)
        {
            $link = $links[$provider['id']] ?? null;
            $status = $link !== null
                ? Translator::Get('oauth.connected_as', ['name' => $link['display_name'] !== '' ? $link['display_name'] : $link['provider_user_id']])
                : Translator::Get('oauth.not_connected');

            if ($link !== null && $provider['unlink_url'] !== '')
            {
                $action = '<form action="' . self::Escape($provider['unlink_url']) . '" method="post" data-confirm="' . self::Escape(Translator::Get('oauth.disconnect_confirm', ['provider' => $provider['name']])) . '">'
                    . '<input type="hidden" name="csrf_token" value="' . self::Escape($csrf) . '">'
                    . '<button type="submit" class="secondary">' . self::Escape(Translator::Get('oauth.disconnect')) . '</button></form>';
            }
            elseif ($link === null && $provider['link_url'] !== '')
            {
                $action = '<a role="button" href="' . self::Escape($provider['link_url']) . '">' . self::Escape(Translator::Get('oauth.connect')) . '</a>';
            }
            else
            {
                $action = '';
            }

            $style = $provider['color'] !== '' ? ' style="--provider-color: ' . $provider['color'] . '"' : '';

            $rows .= '<li class="settings-provider"' . $style . '>'
                . '<i class="ti ' . $provider['icon'] . '" aria-hidden="true"></i>'
                . '<div><strong>' . self::Escape($provider['name']) . '</strong><small>' . self::Escape($status) . '</small></div>'
                . $action . '</li>';
        }

        return '<section class="settings-card" id="settings-connections" aria-labelledby="settings-connections-heading">'
            . '<header class="settings-card-head"><span class="settings-card-icon"><i class="ti ti-plug-connected" aria-hidden="true"></i></span>'
            . '<div><h2 id="settings-connections-heading">' . self::Escape(Translator::Get('oauth.connections')) . '</h2>'
            . '<p>' . self::Escape(Translator::Get('oauth.connections_desc')) . '</p></div></header>'
            . '<ul class="settings-providers">' . $rows . '</ul></section>';
    }

    /**
     * Reset the cached provider list (tests and mod reboots).
     */
    public static function Reset(): void
    {
        self::$providers = null;
    }

    private static function Escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

?>
