<?php

declare(strict_types=1);

namespace App\Forum\Structs;

use App\Classes\Struct;

class CategoryStruct extends Struct
{
    protected bool $rejectUnknownKeys = true;

    /**
     * @var int The unique identifier of the category.
     */
    public int $id = 0;

    /**
     * @var string The name of the category.
     */
    public string $category_name = '';

    /**
     * @var string The description of the category.
     */
    public string $category_desc = '';

    /**
     * @var string The icon associated with the category.
     */
    public string $category_icon = '';

    /**
     * @var int The position of the category.
     */
    public int $category_position = 0;

    /**
     * @var array The array of forums.
     * Note: Can be empty.
     */
    public array $forums = [];
}

?>
