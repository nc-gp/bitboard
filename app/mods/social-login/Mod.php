<?php

declare(strict_types=1);

use App\Classes\Mods\ModContext;
use App\Classes\OAuthLogin;

/**
 * Social Login: Discord, Google, and GitHub sign-in in one mod.
 *
 * Each file in providers/ returns an OAuthLogin definition. A provider's
 * settings are prefixed with its ID (discord_client_id, ...) and its routes
 * live under /mod/social-login/<id>/. A provider without a client ID and
 * secret shows no button. The OAuth2 flow and account handling live in the
 * core (OAuthLogin, LoginProviders).
 */
return static function (ModContext $mod): void {
    foreach (['discord', 'google', 'github'] as $provider)
    {
        $config = require __DIR__ . '/providers/' . $provider . '.php';
        $config['namespace'] = $provider;

        OAuthLogin::Register($mod, $config);
    }
};
