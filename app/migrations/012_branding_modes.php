<?php

declare(strict_types=1);

use App\Classes\Database;

return [
    'version' => 12,
    'name' => 'branding modes',
    'up' => static function (Database $db): void {
        foreach (['forum_logo_mode' => 'image', 'forum_banner_mode' => 'image', 'forum_banner_color' => ''] as $column => $default)
        {
            if (!$db->ColumnExists('bit_settings', $column))
                $db->Query("ALTER TABLE bit_settings ADD COLUMN {$column} VARCHAR(7) NOT NULL DEFAULT '{$default}'");
        }
    },
];
