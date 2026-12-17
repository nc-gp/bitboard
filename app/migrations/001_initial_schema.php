<?php

declare(strict_types=1);

use App\Classes\Database;
use App\Classes\Schema;

return [
    'version' => 1,
    'name' => 'initial schema',
    'up' => static function (Database $db): void {
        Schema::CreateCurrentSchema($db);
    },
];
