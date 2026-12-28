<?php

declare(strict_types=1);

use App\Classes\Database;
use App\Classes\Schema;

return [
    'version' => 6,
    'name' => 'address bans',
    'up' => static function (Database $db): void {
        if (!$db->TableExists('bit_address_bans'))
            Schema::CreateTable($db, 'bit_address_bans');
    },
];
