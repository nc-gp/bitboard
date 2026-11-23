<?php

return [
    'version' => 19,
    'name' => 'add managing mods permission',
    'up' => static function (\App\Classes\Database $db): void {
        // Preserve existing access: every rank that could manage mods through
        // the settings permission receives the dedicated permission.
        $db->Query(
            'UPDATE bit_ranks SET rank_flags = rank_flags | ? WHERE id = 1 OR (rank_flags & ?) > 0',
            \App\Classes\Permissions::MANAGING_MODS,
            \App\Classes\Permissions::MANAGING_SETTINGS
        );
    },
];
