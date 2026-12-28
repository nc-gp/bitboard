<?php

declare(strict_types=1);

use App\Classes\Database;
use App\Classes\Schema;

return [
    'version' => 7,
    'name' => 'post approval',
    'up' => static function (Database $db): void {
        if (!$db->ColumnExists('bit_ranks', 'rank_approval_posts'))
            $db->Query('ALTER TABLE bit_ranks ADD COLUMN rank_approval_posts INT NOT NULL DEFAULT 0');

        if (!$db->ColumnExists('bit_attachments', 'pending_id'))
            $db->Query('ALTER TABLE bit_attachments ADD COLUMN pending_id INT NOT NULL DEFAULT 0');

        if (!$db->TableExists('bit_pending_posts'))
            Schema::CreateTable($db, 'bit_pending_posts');
    },
];
