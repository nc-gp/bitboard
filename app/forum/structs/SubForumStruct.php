<?php

declare(strict_types=1);

namespace App\Forum\Structs;

use App\Classes\Struct;

class SubForumStruct extends Struct
{
    protected bool $rejectUnknownKeys = true;

    /**
     * @var int The unique identifier of the subforum.
     */
    public int $id = 0;

    /**
     * @var int The forum ID to which the subforum belongs.
     */
    public int $forum_id = 0;

    /**
     * @var string The name of the subforum.
     */
    public string $subforum_name = '';

    /**
     * @var string The description of the subforum.
     */
    public string $subforum_desc = '';

    /**
     * @var bool Indicates whether the subforum is locked or not.
     */
    public bool $is_locked = false;
}

?>
