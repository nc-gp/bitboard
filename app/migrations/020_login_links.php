<?php

return [
    'version' => 20,
    'name' => 'add external login links',
    'up' => static function (\App\Classes\Database $db): void {
        \App\Classes\LoginProviders::CreateTable($db);
    },
];
