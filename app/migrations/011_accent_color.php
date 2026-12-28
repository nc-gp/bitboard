<?php

declare(strict_types=1);

use App\Classes\Database;

return [
    'version' => 11,
    'name' => 'accent color',
    'up' => static function (Database $db): void {
        if (!$db->ColumnExists('bit_settings', 'forum_accent'))
            $db->Query("ALTER TABLE bit_settings ADD COLUMN forum_accent VARCHAR(7) NOT NULL DEFAULT ''");
    },
];
