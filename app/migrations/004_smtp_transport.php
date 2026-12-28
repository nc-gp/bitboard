<?php

declare(strict_types=1);

use App\Classes\Database;

return [
    'version' => 4,
    'name' => 'smtp transport',
    'up' => static function (Database $db): void {
        $columns = [
            'smtp_host' => "VARCHAR(255) NOT NULL DEFAULT ''",
            'smtp_port' => 'INT NOT NULL DEFAULT 587',
            'smtp_encryption' => "VARCHAR(16) NOT NULL DEFAULT 'tls'",
            'smtp_username' => "VARCHAR(255) NOT NULL DEFAULT ''",
        ];

        foreach ($columns as $column => $definition)
        {
            if (!$db->ColumnExists('bit_settings', $column))
                $db->Query('ALTER TABLE bit_settings ADD COLUMN ' . $column . ' ' . $definition);
        }
    },
];
