<?php

declare(strict_types=1);

/**
 * Google (OpenID Connect userinfo) provider definition for OAuthLogin::Register().
 * Loaded by the social-login mod; see Mod.php.
 */
return [
    'id' => 'google',
    'name' => 'Google',
    'icon' => 'ti-brand-google',
    'color' => '#4285F4',
    'authorize_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
    'token_url' => 'https://oauth2.googleapis.com/token',
    'scope' => 'openid email profile',
    'authorize_params' => ['prompt' => 'select_account'],
    'user' => static function (callable $http, string $token): array {
        [$status, $user] = $http('GET', 'https://openidconnect.googleapis.com/v1/userinfo', ['Authorization' => 'Bearer ' . $token]);

        if ($status !== 200 || !is_string($user['sub'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $user['sub']))
            throw new RuntimeException('userinfo lookup failed with HTTP ' . $status);

        $email = is_string($user['email'] ?? null) ? $user['email'] : '';
        $name = is_string($user['name'] ?? null) ? $user['name'] : '';

        return [
            'id' => $user['sub'],
            'username' => $name !== '' ? $name : (string) strstr($email, '@', true),
            'display_name' => $name,
            'email' => ($user['email_verified'] ?? false) === true ? $email : '',
            'avatar' => is_string($user['picture'] ?? null) ? $user['picture'] : '',
        ];
    },
];
