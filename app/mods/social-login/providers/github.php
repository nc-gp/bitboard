<?php

declare(strict_types=1);

/**
 * GitHub provider definition for OAuthLogin::Register().
 * Loaded by the social-login mod; see Mod.php.
 */
return [
    'id' => 'github',
    'name' => 'GitHub',
    'icon' => 'ti-brand-github',
    'color' => '#24292F',
    'authorize_url' => 'https://github.com/login/oauth/authorize',
    'token_url' => 'https://github.com/login/oauth/access_token',
    'scope' => 'read:user user:email',
    'user' => static function (callable $http, string $token): array {
        $headers = ['Authorization' => 'Bearer ' . $token, 'X-GitHub-Api-Version' => '2022-11-28'];
        [$status, $user] = $http('GET', 'https://api.github.com/user', $headers);

        if ($status !== 200 || !is_int($user['id'] ?? null))
            throw new RuntimeException('user lookup failed with HTTP ' . $status);

        // The profile email may be hidden or unverified: take the verified primary address.
        $email = '';
        [$status, $emails] = $http('GET', 'https://api.github.com/user/emails', $headers);

        if ($status === 200)
        {
            foreach ($emails as $entry)
            {
                if (is_array($entry) && ($entry['primary'] ?? false) === true && ($entry['verified'] ?? false) === true && is_string($entry['email'] ?? null))
                    $email = $entry['email'];
            }
        }

        return [
            'id' => (string) $user['id'],
            'username' => is_string($user['login'] ?? null) ? $user['login'] : '',
            'display_name' => is_string($user['name'] ?? null) ? $user['name'] : '',
            'email' => $email,
            'avatar' => is_string($user['avatar_url'] ?? null) ? $user['avatar_url'] : '',
        ];
    },
];
