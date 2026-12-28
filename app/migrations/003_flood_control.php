<?php

declare(strict_types=1);

use App\Classes\Database;
use App\Classes\FloodControl;
use App\Classes\Schema;

return [
    'version' => 3,
    'name' => 'flood control',
    'up' => static function (Database $db): void {
        foreach (FloodControl::SETTINGS as $setting)
        {
            if (!$db->ColumnExists('bit_settings', $setting['column']))
                $db->Query('ALTER TABLE bit_settings ADD COLUMN ' . $setting['column'] . ' INT NOT NULL DEFAULT ' . $setting['default']);
        }

        if (!$db->TableExists('bit_flood_control'))
            Schema::CreateTable($db, 'bit_flood_control');
    },
];
