<?php

declare(strict_types=1);

use App\Classes\Database;
use App\Classes\Permissions;

return [
    'version' => 8,
    'name' => 'link posting permission',
    'up' => static function (Database $db): void {
        // Existing ranks keep posting links; ranks without any permission stay empty.
        $db->Query('UPDATE bit_ranks SET rank_flags = rank_flags | ? WHERE rank_flags <> 0', Permissions::POSTING_LINKS);
    },
];
