<?php

declare(strict_types=1);

use App\Classes\Database;
use App\Classes\Schema;

return [
    'version' => 2,
    'name' => 'password reset attempts',
    'up' => static function (Database $db): void {
        if (!$db->TableExists('bit_password_reset_attempts'))
            Schema::CreateTable($db, 'bit_password_reset_attempts');
    },
];
