<?php

declare(strict_types=1);

use App\Classes\Database;
use App\Classes\Schema;

return [
    'version' => 9,
    'name' => 'two-factor authentication',
    'up' => static function (Database $db): void {
        if (!$db->ColumnExists('bit_ranks', 'rank_require_two_factor'))
            $db->Query('ALTER TABLE bit_ranks ADD COLUMN rank_require_two_factor INT NOT NULL DEFAULT 0');

        Schema::CreateTable($db, 'bit_two_factor');
        Schema::CreateTable($db, 'bit_two_factor_codes');
    },
];
