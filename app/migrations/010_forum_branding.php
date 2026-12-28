<?php

declare(strict_types=1);

use App\Classes\Database;

return [
    'version' => 10,
    'name' => 'forum logo and banner',
    'up' => static function (Database $db): void {
        foreach (['forum_logo', 'forum_banner'] as $column)
            if (!$db->ColumnExists('bit_settings', $column))
                $db->Query('ALTER TABLE bit_settings ADD COLUMN ' . $column . " VARCHAR(64) NOT NULL DEFAULT ''");
    },
];
