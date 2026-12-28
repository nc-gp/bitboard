<?php

declare(strict_types=1);

use App\Classes\Database;

return [
    'version' => 13,
    'name' => 'footer logo',
    'up' => static function (Database $db): void {
        if (!$db->ColumnExists('bit_settings', 'forum_footer_logo'))
            $db->Query("ALTER TABLE bit_settings ADD COLUMN forum_footer_logo VARCHAR(64) NOT NULL DEFAULT ''");

        if (!$db->ColumnExists('bit_settings', 'forum_footer_logo_mode'))
            $db->Query("ALTER TABLE bit_settings ADD COLUMN forum_footer_logo_mode VARCHAR(7) NOT NULL DEFAULT 'image'");
    },
];
