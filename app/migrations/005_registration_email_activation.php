<?php

declare(strict_types=1);

use App\Classes\Database;

return [
    'version' => 5,
    'name' => 'registration email activation',
    'up' => static function (Database $db): void {
        if (!$db->ColumnExists('bit_settings', 'registration_email_activation'))
            $db->Query('ALTER TABLE bit_settings ADD COLUMN registration_email_activation TINYINT(1) NOT NULL DEFAULT 1');
    },
];
