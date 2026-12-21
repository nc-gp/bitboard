<?php

declare(strict_types=1);

namespace App\Classes;

use App\Classes\Mods\ModContext;
use RuntimeException;
use Throwable;

/**
 * Shared OAuth2 authorization-code flow (with PKCE) for login provider mods.
 *
 * A provider mod calls OAuthLogin::Register($mod, [...]) with its endpoints and a
 * user callback. This registers the login.providers entry and the routes
 * login, connect, disconnect, and callback under /mod/<slug>/. Account
 * decisions (linking, sign-in, sign-up) stay in LoginProviders.
 *
 * Config keys:
 * - id, name, icon, color: provider definition shown on the buttons.
 * - authorize_url, token_url: OAuth2 endpoints.
 * - scope: requested scopes (space separated).
 * - authorize_params: optional extra query parameters for the authorize URL.
 * - user: callable(callable $http, string $accessToken): array{id: string,
 *   username: string, display_name: string, email: string, avatar?: string}.
 *   The email must be one the provider has verified, or ''. The optional
 *   avatar is an HTTPS URL the core may import when creating an account.
 *   $http($method, $url, $headers, $body) returns [int $status, array $json].
 * - namespace: optional. Lets one mod host several providers: settings are read
 *   as <namespace>_client_id etc. and routes live under /mod/<slug>/<namespace>/.
 *
 * Mod settings read: client_id, client_secret, redirect_uri, allow_signup
 * (each prefixed with "<namespace>_" when a namespace is set).
 */
final class OAuthLogin
{
    private const STATE_LIFETIME = 600;

    /** @param array<string, mixed> $config */
    public static function Register(ModContext $mod, array $config): void
    {
        $provider = (string) $config['id'];
        $name = (string) $config['name'];
        $sessionKey = 'bb_oauth_' . $provider;
        $userReader = $config['user'];
        $namespace = (string) ($config['namespace'] ?? '');

        if ($namespace !== '' && preg_match('/^[a-z][a-z0-9_]{0,31}$/', $namespace) !== 1)
            throw new RuntimeException('Invalid OAuth provider namespace: ' . $namespace);

        $key = static fn (string $name): string => $namespace === '' ? $name : $namespace . '_' . $name;
        $path = static fn (string $name): string => $namespace === '' ? $name : $namespace . '/' . $name;

        $clientId = static fn (): string => trim((string) $mod->setting($key('client_id'), ''));
        $clientSecret = static fn (): string => (string) $mod->setting($key('client_secret'), '');
        $configured = static fn (): bool => $clientId() !== '' && $clientSecret() !== '';
        $redirectUri = static function () use ($mod, $key, $path): string {
            $custom = trim((string) $mod->setting($key('redirect_uri'), ''));

            return $custom !== '' ? $custom : $mod->url($path('callback'));
        };

        $fail = static function (string $page, string $message) use ($mod): void {
            $mod->notice($page, $message);
            $mod->redirect(UrlManager::GetPath() . ($page === 'account' ? 'settings' : 'login'));
        };

        $start = static function (string $intent) use ($mod, $config, $sessionKey, $clientId, $configured, $redirectUri, $fail): void {
            $page = $intent === 'link' ? 'account' : 'login';

            if (!$configured())
                $fail($page, Translator::Get('oauth.not_configured'));

            $state = self::Base64Url(random_bytes(32));
            $verifier = self::Base64Url(random_bytes(48));

            SessionManager::Put($sessionKey, [
                'state' => $state,
                'verifier' => $verifier,
                'intent' => $intent,
                'user_id' => $intent === 'link' ? SessionManager::UserId() : 0,
                'created' => time(),
            ]);

            $mod->redirect((string) $config['authorize_url'] . '?' . http_build_query([
                'response_type' => 'code',
                'client_id' => $clientId(),
                'scope' => (string) $config['scope'],
                'redirect_uri' => $redirectUri(),
                'state' => $state,
                'code_challenge' => self::Base64Url(hash('sha256', $verifier, true)),
                'code_challenge_method' => 'S256',
            ] + (array) ($config['authorize_params'] ?? []), '', '&', PHP_QUERY_RFC3986));
        };

        $mod->filter('login.providers', static function (mixed $providers) use ($mod, $config, $configured, $path): array {
            $providers = is_array($providers) ? $providers : [];

            if (!$configured())
                return $providers;

            $providers[] = [
                'id' => (string) $config['id'],
                'name' => (string) $config['name'],
                'icon' => (string) ($config['icon'] ?? 'ti-login'),
                'color' => (string) ($config['color'] ?? ''),
                'login_url' => $mod->url($path('login')),
                'link_url' => $mod->url($path('connect')),
                'unlink_url' => $mod->url($path('disconnect')),
            ];

            return $providers;
        });

        $mod->route($path('login'), static function () use ($mod, $start): void {
            if ($mod->loggedIn())
                $mod->redirect(UrlManager::GetPath());

            $start('login');
        }, ['methods' => ['GET'], 'login' => true]);

        $mod->route($path('connect'), static function () use ($start): void {
            $start('link');
        }, ['methods' => ['GET'], 'auth' => true]);

        $mod->route($path('disconnect'), static function () use ($mod, $provider, $name): void {
            if ($mod->unlinkProvider($provider, $mod->userId()))
                $mod->notice('account', Translator::Get('oauth.disconnected', ['provider' => $name]), true);

            $mod->redirect(UrlManager::GetPath() . 'settings');
        }, ['methods' => ['POST'], 'auth' => true, 'csrf' => true]);

        $mod->route($path('callback'), static function (array $context) use (
            $mod, $config, $provider, $name, $sessionKey, $userReader, $key,
            $clientId, $clientSecret, $redirectUri, $fail
        ): void {
            $flow = SessionManager::Get($sessionKey);
            SessionManager::Forget($sessionKey);

            $intent = is_array($flow) && ($flow['intent'] ?? '') === 'link' ? 'link' : 'login';
            $page = $intent === 'link' ? 'account' : 'login';
            $state = Request::Query('state');

            if (!is_array($flow) || $state === '' || !hash_equals((string) ($flow['state'] ?? ''), $state)
                || time() - (int) ($flow['created'] ?? 0) > self::STATE_LIFETIME)
            {
                $fail($page, Translator::Get('oauth.expired'));
            }

            if (Request::HasQuery('error'))
                $fail($page, Translator::Get('oauth.cancelled', ['provider' => $name]));

            $code = Request::Query('code');

            if ($code === '' || strlen($code) > 1024)
                $fail($page, Translator::Get('oauth.failed', ['provider' => $name]));

            try
            {
                [$status, $token] = self::Http('POST', (string) $config['token_url'], ['Content-Type' => 'application/x-www-form-urlencoded'], http_build_query([
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => $redirectUri(),
                    'client_id' => $clientId(),
                    'client_secret' => $clientSecret(),
                    'code_verifier' => (string) $flow['verifier'],
                ]));

                if ($status !== 200 || !isset($token['access_token']) || !is_string($token['access_token']))
                    throw new RuntimeException('token exchange failed with HTTP ' . $status . ' ' . (string) ($token['error'] ?? ''));

                $user = $userReader([self::class, 'Http'], $token['access_token']);
                $externalId = (string) ($user['id'] ?? '');

                if ($externalId === '' || strlen($externalId) > 191)
                    throw new RuntimeException('provider returned no user ID');
            }
            catch (Throwable $e)
            {
                Log::Warning('BitBoard ' . $name . ' login failed: ' . $e->getMessage());
                $fail($page, Translator::Get('oauth.failed', ['provider' => $name]));
            }

            $username = (string) ($user['username'] ?? '');
            $displayName = (string) ($user['display_name'] ?? '');
            $displayName = $displayName !== '' ? $displayName : $username;
            $email = (string) ($user['email'] ?? '');
            $avatarUrl = (string) ($user['avatar'] ?? '');

            try
            {
                if ($intent === 'link')
                {
                    // The member who started the link must still be the one signed in.
                    if (!$mod->loggedIn() || $mod->userId() !== (int) ($flow['user_id'] ?? 0))
                        $fail('login', Translator::Get('oauth.expired'));

                    $mod->linkProvider($provider, $externalId, $mod->userId(), $displayName);
                    $mod->notice('account', Translator::Get('oauth.connected', ['provider' => $name]), true);
                    $mod->redirect(UrlManager::GetPath() . 'settings');
                }

                if ($mod->loggedIn())
                    $mod->redirect(UrlManager::GetPath());

                $userId = $mod->providerUser($provider, $externalId);

                if ($userId === 0)
                {
                    if (!(bool) $mod->setting($key('allow_signup'), true))
                        throw new LoginProviderException(Translator::Get('oauth.signup_disabled', ['provider' => $name]));

                    if ($email === '')
                        throw new LoginProviderException(Translator::Get('oauth.email_required'));

                    $preferred = self::PreferredUsername($user);
                    $userId = $mod->registerWithProvider($context['data'], $provider, $externalId, $preferred, $email, $displayName, $avatarUrl);
                }

                $mod->loginWithProvider($userId, $provider);
            }
            catch (LoginProviderException $e)
            {
                $fail($page, $e->getMessage());
            }

            $mod->redirect(UrlManager::GetPath());
        }, ['methods' => ['GET'], 'login' => true]);
    }

    /**
     * Forum username candidate from a provider profile.
     *
     * The provider username (handle) is preferred over the display name, which
     * is often shorter or free-form (for example a two-character Discord
     * global name). LoginProviders::AvailableUsername() sanitizes the value
     * and makes it unique.
     */
    public static function PreferredUsername(array $user): string
    {
        $username = trim((string) ($user['username'] ?? ''));

        return $username !== '' ? $username : trim((string) ($user['display_name'] ?? ''));
    }

    /**
     * Minimal HTTPS JSON client: cURL when available, PHP streams otherwise.
     *
     * @param array<string, string> $headers
     * @return array{0: int, 1: array<mixed>}
     */
    public static function Http(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        if (!str_starts_with($url, 'https://'))
            throw new RuntimeException('only HTTPS endpoints are allowed');

        $headerLines = ['Accept: application/json', 'User-Agent: BitBoard-Login/1.0'];

        foreach ($headers as $key => $value)
            $headerLines[] = $key . ': ' . $value;

        if (function_exists('curl_init'))
        {
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $headerLines,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            ]);

            if ($body !== null)
                curl_setopt($curl, CURLOPT_POSTFIELDS, $body);

            $response = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $error = curl_error($curl);
            curl_close($curl);

            if ($response === false)
                throw new RuntimeException('request failed: ' . $error);
        }
        else
        {
            $context = stream_context_create(['http' => [
                'method' => $method,
                'header' => implode("\r\n", $headerLines),
                'content' => $body ?? '',
                'timeout' => 10,
                'ignore_errors' => true,
                'follow_location' => 0,
            ]]);

            $response = @file_get_contents($url, false, $context);
            $status = 0;

            foreach ($http_response_header ?? [] as $line)
            {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match))
                    $status = (int) $match[1];
            }

            if ($response === false)
                throw new RuntimeException('request failed');
        }

        $decoded = json_decode((string) $response, true);

        return [$status, is_array($decoded) ? $decoded : []];
    }

    private static function Base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
