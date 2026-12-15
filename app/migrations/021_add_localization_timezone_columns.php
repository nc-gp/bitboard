<?php

return [
    'version' => 21,
    'name' => 'add localization and timezone columns',
    'up' => static function (\App\Classes\Database $db): void {
        $settings = [
            'forum_locale' => "VARCHAR(8) NOT NULL DEFAULT 'en'",
            'forum_timezone' => "VARCHAR(64) NOT NULL DEFAULT 'UTC'",
        ];

        foreach ($settings as $column => $definition)
        {
            if (!\App\Classes\Migrator::ColumnExists($db, 'bit_settings', $column))
                $db->Query('ALTER TABLE bit_settings ADD COLUMN `' . $column . '` ' . $definition);
        }

        $accounts = [
            'locale' => "VARCHAR(8) NOT NULL DEFAULT ''",
            'timezone' => "VARCHAR(64) NOT NULL DEFAULT ''",
            'notify_replies' => 'TINYINT(1) NOT NULL DEFAULT 1',
            'notify_mentions' => 'TINYINT(1) NOT NULL DEFAULT 1',
            'notify_reactions' => 'TINYINT(1) NOT NULL DEFAULT 1',
        ];

        foreach ($accounts as $column => $definition)
        {
            if (!\App\Classes\Migrator::ColumnExists($db, 'bit_accounts', $column))
                $db->Query('ALTER TABLE bit_accounts ADD COLUMN `' . $column . '` ' . $definition);
        }
    },
];
