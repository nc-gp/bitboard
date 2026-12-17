<?php

use App\Classes\Database;
use App\Classes\Schema;

return [
    'version' => 23,
    'name' => 'use explicit timestamp updates',
    'up' => static function (Database $db): void {
        if ($db->Driver() === 'sqlite')
        {
            foreach ([
                'trg_bit_threads_thread_edited_timestamp_on_update',
                'trg_bit_posts_post_edited_timestamp_on_update',
                'trg_bit_thread_reads_updated_at_on_update',
            ] as $trigger)
            {
                $db->Query('DROP TRIGGER IF EXISTS "' . $trigger . '"');
            }

            return;
        }

        // Remove implicit ON UPDATE CURRENT_TIMESTAMP behavior from existing
        // MySQL tables; application updates now write edited timestamps
        // explicitly in UTC.
        $columns = [
            ['bit_threads', 'thread_edited_timestamp'],
            ['bit_posts', 'post_edited_timestamp'],
            ['bit_thread_reads', 'updated_at'],
            ['bit_account_tokens', 'expires_at'],
        ];

        foreach ($columns as [$table, $column])
        {
            $db->Query('ALTER TABLE ' . $table . ' MODIFY ' . $column . ' ' . Schema::MySqlColumnDefinition($table, $column));
        }
    },
];
