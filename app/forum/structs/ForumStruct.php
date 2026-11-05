<?php

declare(strict_types=1);

namespace App\Forum\Structs;

use App\Classes\Struct;

class ForumStruct extends Struct
{
    protected bool $rejectUnknownKeys = true;

    /**
     * @var int The unique identifier of the forum.
     */
    public int $id = 0;

    /**
     * @var int The category ID to which the forum belongs.
     */
    public int $category_id = 0;

    /**
     * @var string The name of the forum.
     */
    public string $forum_name = '';

    /**
     * @var string The description of the forum.
     */
    public string $forum_desc = '';

    /**
     * @var string The icon associated with the forum.
     */
    public string $forum_icon = '';

    /**
     * @var int The position of the forum in the category.
     */
    public int $forum_position = 0;

    /**
     * @var bool Indicates whether the forum is locked or not.
     */
    public bool $is_locked = false;

    /**
     * @var int The count of threads in the forum.
     * Note: Can be 0.
     */
    public int $thread_count = 0;

    /**
     * @var int The count of posts in the forum.
     * Note: Can be 0.
     */
    public int $post_count = 0;

    /**
     * @var array The array of subforums.
     * Note: Can be empty.
     */
    public array $subforums = [];
}

?>
