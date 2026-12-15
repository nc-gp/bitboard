<?php

declare(strict_types=1);

use App\Classes\Mods\ModContext;
use App\Classes\OAuthLogin;

/**
 * Discord login provider. The OAuth2 flow and account handling live in the
 * core (OAuthLogin, LoginProviders); this mod only describes Discord.
 */
return static function (ModContext $mod): void {
    OAuthLogin::Register($mod, [
        'id' => 'discord',
        'name' => 'Discord',
        'icon' => 'ti-brand-discord',
        'color' => '#5865F2',
        'authorize_url' => 'https://discord.com/oauth2/authorize',
        'token_url' => 'https://discord.com/api/oauth2/token',
        'scope' => 'identify email',
        'authorize_params' => ['prompt' => 'none'],
        'user' => static function (callable $http, string $token): array {
            [$status, $user] = $http('GET', 'https://discord.com/api/users/@me', ['Authorization' => 'Bearer ' . $token]);

            if ($status !== 200 || !is_string($user['id'] ?? null) || !preg_match('/^\d{1,32}$/', $user['id']))
                throw new RuntimeException('user lookup failed with HTTP ' . $status);

            return [
                'id' => $user['id'],
                'username' => is_string($user['username'] ?? null) ? $user['username'] : '',
                'display_name' => is_string($user['global_name'] ?? null) ? $user['global_name'] : '',
                'email' => ($user['verified'] ?? false) === true && is_string($user['email'] ?? null) ? $user['email'] : '',
            ];
        },
    ]);
};
