<?php

declare(strict_types=1);

/**
 * Discord provider definition for OAuthLogin::Register().
 * Loaded by the social-login mod; see Mod.php.
 */
return [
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

        $avatarHash = is_string($user['avatar'] ?? null) && preg_match('/^[A-Za-z0-9_]+$/', $user['avatar']) === 1
            ? $user['avatar']
            : '';
        $avatar = $avatarHash !== ''
            ? 'https://cdn.discordapp.com/avatars/' . $user['id'] . '/' . $avatarHash . '.' . (str_starts_with($avatarHash, 'a_') ? 'gif' : 'png') . '?size=128'
            : '';

        return [
            'id' => $user['id'],
            'username' => is_string($user['username'] ?? null) ? $user['username'] : '',
            'display_name' => is_string($user['global_name'] ?? null) ? $user['global_name'] : '',
            'email' => ($user['verified'] ?? false) === true && is_string($user['email'] ?? null) ? $user['email'] : '',
            'avatar' => $avatar,
        ];
    },
];
